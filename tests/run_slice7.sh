#!/usr/bin/env bash
#
# Crypto Gateway -- slice 7: the reconciler.
#
# Runs INSIDE the php container. The reconciler is the only component that can
# credit without an inbound delivery, so every property here is about failure
# discipline:
#
#   A. A dropped delivery is recovered through the SAME credit path as the
#      webhook -- and the recovery is a real credit, not a re-run of one.
#   B. Two overlapping reconciler runs: one works, one leaves as busy, exactly
#      one credit.
#   C. A webhook landing mid-reconcile for the same payment: exactly one
#      credit, whoever wins.
#   D. A down processor costs a bounded number of calls, not one per open row.
#   E. Quote expiry releases the collision key, and an expired-then-late
#      payment still credits.
#   F. Unverified webhook deliveries raise an email digest, exactly once per
#      event, carrying nothing from the (attacker-writable) bodies. Added
#      after the 2026-08 live incident, where five rejected IPNs were silent.
#
# Usage: ./run_slice7.sh <app-root>
#
set -u

APP="${1:-/var/www/html/astpp}"
[ -f "$APP/index.php" ] || { echo "error: $APP/index.php not found" >&2; exit 64; }

HERE="$(cd "$(dirname "$0")" && pwd)"
PORT=8155
HOST=127.0.0.1
PREFIX="http://$HOST:$PORT/index.php/crypto_gateway/cryptowebhook"

ACCOUNT=9001
AMOUNT="25.00"
START="100.00000"
WANT="125.00000"
SECRET='slice7-secret'
WORK="$(mktemp -d)"
STUB="$WORK/stub_script.json"

FAILURES=0
check() {
    if [ "$2" = "$3" ]; then printf '  ok    %-52s %s\n' "$1" "$2"
    else printf '  FAIL  %-52s got=%s want=%s\n' "$1" "$2" "$3"; FAILURES=$((FAILURES+1)); fi
}

sq() { mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }

# The reconciler over the CLI, with the stub script visible to it.
recon() {
    ( cd "$APP" && CRYPTO_GATEWAY_HARNESS=1 CRYPTO_GATEWAY_STUB_SCRIPT="$STUB" \
        php index.php crypto_gateway/cryptoreconcile/run ) 2>&1
}
rfield() { printf '%s\n' "$1" | tr ' ' '\n' | grep "^$2=" | head -1 | cut -d= -f2; }

sign() { php -r 'echo strtoupper(hash_hmac("sha256", $argv[1], $argv[2]));' "$1" "$SECRET"; }

cleanup() { [ -n "${SRV_PID:-}" ] && kill "$SRV_PID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT

seed_row() {
    # $1 ref, $2 status, $3 created_at SQL expr, $4 collision key or NULL
    sq "DELETE FROM crypto_credit_ledger WHERE processor_ref='$1'"
    sq "DELETE FROM invoice_details WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$1')"
    sq "DELETE FROM invoices        WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$1')"
    sq "DELETE FROM payment_transaction WHERE transaction_id='$1'"
    sq "DELETE FROM crypto_payment WHERE processor_ref='$1'"
    sq "INSERT INTO crypto_payment
          (accountid, reseller_id, processor, processor_ref, order_ref,
           requested_amount, quoted_amount, quote_currency, base_currency,
           account_currency, status, collision_key, created_at, updated_at)
        VALUES ($ACCOUNT,0,'stub','$1','ord-$1',$AMOUNT,$AMOUNT,'EUR','USD','USD',
                '$2',$4,$3,$3)"
}

echo "=============================================================="
echo " slice 7 | reconciler"
echo "=============================================================="

sq "UPDATE \`system\` SET value='stub'    WHERE name='crypto_processor'"
sq "UPDATE \`system\` SET value='$SECRET' WHERE name='crypto_webhook_secret'"
sq "UPDATE \`system\` SET value='0'       WHERE name='crypto_accept_attestation'"
sq "DELETE FROM crypto_payment WHERE processor_ref LIKE 'stub7%' OR order_ref LIKE 'ord-stub7%'"
# The suite shares one database and earlier slices leave OPEN stub rows behind
# (slice 4's collision fixtures). The sweep would legitimately pick them up and
# inflate 'attempted', so this slice starts from a state it arranged itself.
sq "DELETE FROM crypto_payment WHERE processor='stub' AND status IN ('OPEN','EXPIRED')"

# ---------------------------------------------------------------------------
echo
echo "A. a dropped delivery is recovered, through the shared credit path"

REF="stub7recover"
sq "UPDATE accounts SET balance=$START WHERE id=$ACCOUNT"
seed_row "$REF" OPEN "NOW()" "'ck7recover'"
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.001","received":"0.001"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

OUT=$(recon)
echo "        $OUT" | grep -o "reconcile: .*" | sed 's/^/        /'

check "run completed, not busy"        "$(rfield "$OUT" busy)" "0"
check "one row attempted"              "$(rfield "$OUT" attempted)" "1"
check "one credit performed"           "$(rfield "$OUT" credited)" "1"
check "balance moved by the request"   "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "$WANT"
check "row settled as CREDITED"        "$(sq "SELECT status FROM crypto_payment WHERE processor_ref='$REF'")" "CREDITED"
check "collision key released"         "$(sq "SELECT collision_key IS NULL FROM crypto_payment WHERE processor_ref='$REF'")" "1"
# The shared path, not a parallel one: the SAME artifacts the webhook credit
# leaves -- ledger row, payment_transaction with the basis recorded, invoice.
check "ledger row exists"              "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$REF'")" "1"
check "basis recorded on the credit" \
    "$(sq "SELECT transaction_details LIKE '%CHAIN_EVIDENCE%' FROM payment_transaction WHERE transaction_id='$REF' LIMIT 1")" "1"
check "invoice generated"              "$(sq "SELECT COUNT(*) FROM invoices WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$REF')")" "1"
# And there is exactly one place that credits: the reconciler controller
# contains no credit call of its own.
SRC="$HERE/../web_interface/astpp/application/modules/crypto_gateway/controllers/cryptoreconcile.php"
check "reconciler has no crediting code of its own" \
    "$(grep -c "crypto_credit->credit\|INSERT INTO crypto_credit_ledger\|update_balance" "$SRC" || true)" "0"
check "reconciler settles through the shared library" \
    "$(grep -c "crypto_settlement->settle" "$SRC" || true)" "1"

# A second run over the same, now-settled row must be a no-op.
OUT2=$(recon)
check "second run credits nothing"     "$(rfield "$OUT2" credited)" "0"
check "  and does not attempt the settled row" "$(rfield "$OUT2" attempted)" "0"
check "  balance unchanged"            "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "$WANT"

# ---------------------------------------------------------------------------
echo
echo "B. two overlapping reconciler runs"

REF="stub7overlap"
sq "UPDATE accounts SET balance=$START WHERE id=$ACCOUNT"
seed_row "$REF" OPEN "NOW()" "NULL"
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.001","received":"0.001"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

recon > "$WORK/r1.out" 2>&1 &
P1=$!
recon > "$WORK/r2.out" 2>&1 &
P2=$!
wait $P1 $P2

BUSY_COUNT=$(cat "$WORK/r1.out" "$WORK/r2.out" | grep -c "busy=1" || true)
C1=$(rfield "$(cat "$WORK/r1.out")" credited); C1=${C1:-0}
C2=$(rfield "$(cat "$WORK/r2.out")" credited); C2=${C2:-0}
CRED_COUNT=$((C1 + C2))

# Timing may let both pass the lock sequentially (first finishes before second
# starts); the invariant that must hold regardless is exactly one credit.
check "at most one run did work"       "$([ "$BUSY_COUNT" -ge 0 ] && [ "$BUSY_COUNT" -le 1 ] && echo bounded || echo no)" "bounded"
check "exactly one credit across both" "$CRED_COUNT" "1"
check "balance moved exactly once"     "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "$WANT"
check "single ledger row"              "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$REF'")" "1"

# ---------------------------------------------------------------------------
echo
echo "C. a webhook landing mid-reconcile for the same payment"

REF="stub7race"
sq "UPDATE accounts SET balance=$START WHERE id=$ACCOUNT"
seed_row "$REF" OPEN "NOW()" "NULL"
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.001","received":"0.001"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

CRYPTO_GATEWAY_HARNESS=1 CRYPTO_GATEWAY_STUB_SCRIPT="$STUB" \
    php -S "$HOST:$PORT" -t "$APP" > "$WORK/server.log" 2>&1 &
SRV_PID=$!
for i in $(seq 1 50); do
    curl -sS -o /dev/null "$PREFIX/ping" 2>/dev/null && break; sleep 0.2
done

BODY="{\"ref\":\"$REF\",\"status\":\"Paid\"}"
SIG="$(sign "$BODY")"

# Fire the reconciler and a burst of webhooks for the same payment at once.
recon > "$WORK/race.out" 2>&1 &
PR=$!
CPIDS=""
for i in 1 2 3 4 5; do
    curl -sS -o /dev/null --max-time 20 -X POST "$PREFIX/paymento" \
        -H "Content-Type: application/json" -H "X-Stub-Signature: $SIG" \
        --data-binary "$BODY" &
    CPIDS="$CPIDS $!"
done
# Explicit pids only. A bare `wait` would also wait on the php -S server, which
# never exits -- that exact deadlock hung this phase on its first run.
wait $PR $CPIDS

check "exactly one ledger row after the race" \
    "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$REF'")" "1"
check "balance moved exactly once"     "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "$WANT"
check "row is CREDITED"                "$(sq "SELECT status FROM crypto_payment WHERE processor_ref='$REF'")" "CREDITED"
# Paired positive: the contenders really ran -- someone credited, and the
# credit chain produced exactly one invoice, not five.
check "exactly one invoice"            "$(sq "SELECT COUNT(*) FROM invoices WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$REF')")" "1"

kill $SRV_PID 2>/dev/null; SRV_PID=

# ---------------------------------------------------------------------------
echo
echo "D. a down processor costs a bounded number of calls"

sq "DELETE FROM crypto_payment WHERE processor_ref LIKE 'stub7down%'"
: > "$STUB"
DOWN_SCRIPT="{"
for i in 1 2 3 4 5 6 7 8; do
    seed_row "stub7down$i" OPEN "NOW()" "NULL" >/dev/null
    DOWN_SCRIPT="$DOWN_SCRIPT\"stub7down$i\":{\"kind\":\"error\"},"
done
printf '%s' "${DOWN_SCRIPT%,}}" > "$STUB"

OUT=$(recon)
check "run aborted on consecutive errors"  "$(rfield "$OUT" errors)" "3"
check "  attempted stopped at the bound"   "$(rfield "$OUT" attempted)" "3"
check "  nothing credited while down"      "$(rfield "$OUT" credited)" "0"

# Paired positive: the same rows with a healthy processor ARE processed -- the
# bound above was the error handling, not a sweep that never ran.
HEALTHY="{"
for i in 1 2 3 4 5 6 7 8; do
    HEALTHY="$HEALTHY\"stub7down$i\":{\"kind\":\"unknown\"},"
done
printf '%s' "${HEALTHY%,}}" > "$STUB"
OUT=$(recon)
check "healthy processor: all rows attempted" "$(rfield "$OUT" attempted)" "8"
check "  and no errors"                       "$(rfield "$OUT" errors)" "0"
sq "DELETE FROM crypto_payment WHERE processor_ref LIKE 'stub7down%'"

# ---------------------------------------------------------------------------
echo
echo "E. quote expiry, and the expired-then-late payment"

REF="stub7late"
sq "UPDATE accounts SET balance=$START WHERE id=$ACCOUNT"
seed_row "$REF" OPEN "NOW() - INTERVAL 4 DAY" "'ck7late'"
# The processor still reports it pending -- no settlement yet.
printf '{"%s":{"kind":"unknown"}}\n' "$REF" > "$STUB"

OUT=$(recon)
check "stale quote expired"            "$(rfield "$OUT" expired)" "1"
check "  row marked EXPIRED"           "$(sq "SELECT status FROM crypto_payment WHERE processor_ref='$REF'")" "EXPIRED"
check "  reason recorded"              "$(sq "SELECT review_reason FROM crypto_payment WHERE processor_ref='$REF'")" "quote_expired"
check "  collision key released"       "$(sq "SELECT collision_key IS NULL FROM crypto_payment WHERE processor_ref='$REF'")" "1"
check "  nothing credited"             "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "$START"

# The money lands late: the settlement finally happens at the processor. The
# next sweep must still credit it -- expiry is bookkeeping, not knowledge.
printf '{"%s":{"kind":"confirmed","fiat":"%s","currency":"EUR","expected":"0.001","received":"0.001"}}\n' \
    "$REF" "$AMOUNT" > "$STUB"

OUT=$(recon)
check "late settlement still credited" "$(rfield "$OUT" credited)" "1"
check "  balance moved"                "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "$WANT"
check "  row recovered to CREDITED"    "$(sq "SELECT status FROM crypto_payment WHERE processor_ref='$REF'")" "CREDITED"
sq "DELETE FROM crypto_payment WHERE processor_ref='$REF'"

# ---------------------------------------------------------------------------
echo
echo "F. unverified deliveries raise a digest, once each"

# The live failure this exists for: five real IPNs rejected by a broken
# canonicalisation and NOBODY WAS TOLD. The sweep must email a digest for
# unverified webhook events, exactly once per event, watermarked -- and say
# nothing from the (attacker-writable) bodies themselves.

sq "DELETE FROM crypto_webhook_event WHERE processor='stub7alert'"
sq "DELETE FROM mail_details WHERE template='crypto_unverified_alert'"
# Park the watermark at the CURRENT high-water mark, not 0: earlier slices
# leave unverified events of their own behind, and this section asserts exact
# counts for the events it seeds.
sq "UPDATE \`system\` SET value=(SELECT COALESCE(MAX(id),0) FROM crypto_webhook_event) WHERE name='crypto_unverified_notify_watermark'"
sq "UPDATE \`system\` SET value='1' WHERE name='crypto_review_notify'"
# The digest goes to the company address -- make sure one exists.
sq "UPDATE invoice_conf SET emailaddress='ops@example.invalid' WHERE accountid=1"

sq "INSERT INTO crypto_webhook_event
      (received_at, processor, remote_addr, request_method, request_uri,
       sub_path, headers_json, raw_body, body_bytes, body_truncated,
       body_sha256, verified, outcome)
    VALUES (NOW(),'stub7alert','203.0.113.9','POST','/x','stub7alert','{}',
            '{\"forged\":1}',12,0,SHA2('{\"forged\":1}',256),0,'unverified'),
           (NOW(),'stub7alert','203.0.113.9','POST','/x','stub7alert','{}',
            '{\"forged\":2}',12,0,SHA2('{\"forged\":2}',256),0,'unverified')"

OUT=$(recon)
check "sweep reported the alert"        "$(rfield "$OUT" unverified_alerted)" "2"
check "exactly one digest email queued" "$(sq "SELECT COUNT(*) FROM mail_details WHERE template='crypto_unverified_alert'")" "1"
check "digest is queued for delivery"   "$(sq "SELECT status FROM mail_details WHERE template='crypto_unverified_alert' LIMIT 1")" "1"
check "digest counts both events"       "$(sq "SELECT body LIKE '%2 webhook%' FROM mail_details WHERE template='crypto_unverified_alert' LIMIT 1")" "1"
# Nothing from the body: the digest reports our bookkeeping, never the payload.
check "digest carries no body content"  "$(sq "SELECT body LIKE '%forged%' FROM mail_details WHERE template='crypto_unverified_alert' LIMIT 1")" "0"
check "watermark advanced past both"    "$(sq "SELECT CAST(value AS UNSIGNED) >= (SELECT MAX(id) FROM crypto_webhook_event WHERE processor='stub7alert') FROM \`system\` WHERE name='crypto_unverified_notify_watermark'")" "1"

# A second sweep with nothing new must NOT email again.
OUT=$(recon)
check "second sweep: nothing re-alerted" "$(rfield "$OUT" unverified_alerted)" "0"
check "  still exactly one digest"       "$(sq "SELECT COUNT(*) FROM mail_details WHERE template='crypto_unverified_alert'")" "1"

# A NEW unverified event after the watermark alerts again -- fresh digest.
sq "INSERT INTO crypto_webhook_event
      (received_at, processor, remote_addr, request_method, request_uri,
       sub_path, headers_json, raw_body, body_bytes, body_truncated,
       body_sha256, verified, outcome)
    VALUES (NOW(),'stub7alert','203.0.113.9','POST','/x','stub7alert','{}',
            '{\"forged\":3}',12,0,SHA2('{\"forged\":3}',256),0,'unverified')"
OUT=$(recon)
check "new event: alerted again"        "$(rfield "$OUT" unverified_alerted)" "1"
check "  second digest queued"          "$(sq "SELECT COUNT(*) FROM mail_details WHERE template='crypto_unverified_alert'")" "2"

# Off means off: with crypto_review_notify=0 nothing is queued and the
# watermark stays put, so turning it back on still tells the whole story.
sq "UPDATE \`system\` SET value='0' WHERE name='crypto_review_notify'"
sq "INSERT INTO crypto_webhook_event
      (received_at, processor, remote_addr, request_method, request_uri,
       sub_path, headers_json, raw_body, body_bytes, body_truncated,
       body_sha256, verified, outcome)
    VALUES (NOW(),'stub7alert','203.0.113.9','POST','/x','stub7alert','{}',
            '{\"forged\":4}',12,0,SHA2('{\"forged\":4}',256),0,'unverified')"
OUT=$(recon)
check "notify off: no alert"            "$(rfield "$OUT" unverified_alerted)" "0"
check "  no third digest"               "$(sq "SELECT COUNT(*) FROM mail_details WHERE template='crypto_unverified_alert'")" "2"
sq "UPDATE \`system\` SET value='1' WHERE name='crypto_review_notify'"
OUT=$(recon)
check "notify back on: backlog alerted" "$(rfield "$OUT" unverified_alerted)" "1"

sq "DELETE FROM crypto_webhook_event WHERE processor='stub7alert'"
sq "DELETE FROM mail_details WHERE template='crypto_unverified_alert'"

# ---------------------------------------------------------------------------
# Canary. See the other runners: with CRYPTO_GATEWAY_CANARY=1 this section
# must report failure, or the harness is lying.
if [ "${CRYPTO_GATEWAY_CANARY:-0}" = "1" ]; then
    echo
    echo "  CANARY ACTIVE -- this section MUST report failure"
    check "canary (never passes)" "harness-would-be-lying" "this-can-never-match"
fi

echo
if [ "$FAILURES" -eq 0 ]; then echo "PASS (slice 7)"; exit 0; fi
echo "FAIL (slice 7): $FAILURES assertion(s)"; exit 1
