#!/usr/bin/env bash
#
# Crypto Gateway -- slice 4: the customer flow.
#
# Runs INSIDE the php container.
#
#   A. Quote math, including under de_DE.UTF-8 (delegated to quote_probe.php).
#   B. Two forced-identical quotes land on different quoted_amount values,
#      with the collision path proven to have executed rather than inferred.
#   C. A de_DE run produces a balance delta identical to en_US, end to end
#      through the real credit path.
#   D. Prepaid only, and the account comes from the session -- there is no code
#      path that reads one from the request.
#   E. NOWPayments sandbox round trip. Requires credentials and a publicly
#      reachable callback URL; SKIPS LOUDLY rather than silently when absent.
#
# Usage: ./run_slice4.sh <app-root>
#
set -u

APP="${1:-/var/www/html/astpp}"
[ -f "$APP/index.php" ] || { echo "error: $APP/index.php not found" >&2; exit 64; }

HERE="$(cd "$(dirname "$0")" && pwd)"
PORT=8151
HOST=127.0.0.1
PREFIX="http://$HOST:$PORT/index.php/crypto_gateway"

ACCOUNT=9001
POSTPAID=9002
WORK="$(mktemp -d)"

FAILURES=0
SKIPPED=0
check() {
    if [ "$2" = "$3" ]; then printf '  ok    %-52s %s\n' "$1" "$2"
    else printf '  FAIL  %-52s got=%s want=%s\n' "$1" "$2" "$3"; FAILURES=$((FAILURES+1)); fi
}
skip() { printf '  SKIP  %-52s %s\n' "$1" "$2"; SKIPPED=$((SKIPPED+1)); }

sq() { mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }
ci() { ( cd "$APP" && CRYPTO_GATEWAY_HARNESS=1 php index.php "$1" ) 2>&1; }

cleanup() { [ -n "${SRV_PID:-}" ] && kill "$SRV_PID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT

echo "=============================================================="
echo " slice 4 | customer flow"
echo "=============================================================="

# ---------------------------------------------------------------------------
echo
echo "A. quote math"
# NOT `php ... | sed ... || FAILURES=...`. A pipeline's exit status is its LAST
# stage, so piping through sed for indentation reports sed's success and throws
# away php's failure -- which is exactly what happened: the quote math failed
# two assertions and this section reported PASS. Capture first, then indent.
if php "$HERE/quote_probe.php" > "$WORK/quote.out" 2>&1; then
    sed 's/^/  /' "$WORK/quote.out"
else
    sed 's/^/  /' "$WORK/quote.out"
    FAILURES=$((FAILURES+1))
fi

# ---------------------------------------------------------------------------
echo
echo "B. two forced-identical quotes cannot share a quoted amount"

sq "DELETE FROM crypto_payment WHERE order_ref LIKE 'slice4%'"

# Force BOTH quotes to want the same offset, which is what makes this a test of
# the UNIQUE constraint rather than of the randomness. Without forcing, two
# quotes differ ~99% of the time by luck and the collision path never runs.
KEY=$(php -r '
define("BASEPATH", __DIR__);
require_once $argv[1];
$q = new Crypto_quote(array("markup_percent" => "0", "min_topup" => "5",
    "offset_source" => function ($lo, $hi) { return 42; }));
$r = $q->quote("500.00", "stub", "EUR");
echo $r["quoted_amount"], " ", $r["collision_key"];
' "$HERE/../web_interface/astpp/application/modules/crypto_gateway/libraries/Crypto_quote.php")

QUOTED=$(echo "$KEY" | cut -d' ' -f1)
CKEY=$(echo "$KEY" | cut -d' ' -f2)
check "forced quote is deterministic" "$QUOTED" "500.42000"

ins() {
    sq "INSERT INTO crypto_payment
          (accountid, reseller_id, processor, processor_ref, order_ref,
           requested_amount, markup_amount, offset_amount, quoted_amount,
           quote_currency, base_currency, account_currency, status,
           collision_key, created_at, updated_at)
        VALUES ($ACCOUNT,0,'stub','pending:$1','$1',500.00000,0,0.42000,$QUOTED,
                'EUR','USD','USD','OPEN','$2',NOW(),NOW())" >/dev/null 2>&1
    sq "SELECT COUNT(*) FROM crypto_payment WHERE order_ref='$1'"
}

FIRST=$(ins slice4a "$CKEY")
check "first quote is accepted" "$FIRST" "1"

# The second, with the identical forced offset, must be refused by the database.
SECOND=$(ins slice4b "$CKEY")
check "identical second quote is REFUSED by the constraint" "$SECOND" "0"

# Paired positive: the refusal is the constraint doing its job, not the insert
# being broken. A re-rolled offset on the same base amount must succeed.
REKEY=$(php -r '
define("BASEPATH", __DIR__);
require_once $argv[1];
$q = new Crypto_quote(array("markup_percent" => "0", "min_topup" => "5",
    "offset_source" => function ($lo, $hi) { return 43; }));
$r = $q->quote("500.00", "stub", "EUR");
echo $r["quoted_amount"], " ", $r["collision_key"];
' "$HERE/../web_interface/astpp/application/modules/crypto_gateway/libraries/Crypto_quote.php")
REQUOTED=$(echo "$REKEY" | cut -d' ' -f1)
RECKEY=$(echo "$REKEY" | cut -d' ' -f2)

sq "INSERT INTO crypto_payment
      (accountid, reseller_id, processor, processor_ref, order_ref,
       requested_amount, markup_amount, offset_amount, quoted_amount,
       quote_currency, base_currency, account_currency, status,
       collision_key, created_at, updated_at)
    VALUES ($ACCOUNT,0,'stub','pending:slice4c','slice4c',500.00000,0,0.43000,$REQUOTED,
            'EUR','USD','USD','OPEN','$RECKEY',NOW(),NOW())" >/dev/null 2>&1

check "a re-rolled offset IS accepted" \
    "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE order_ref='slice4c'")" "1"
check "the two stored quotes differ" \
    "$(sq "SELECT COUNT(DISTINCT quoted_amount) FROM crypto_payment WHERE order_ref IN ('slice4a','slice4c')")" "2"
check "both are the same requested amount" \
    "$(sq "SELECT COUNT(DISTINCT requested_amount) FROM crypto_payment WHERE order_ref IN ('slice4a','slice4c')")" "1"

# ---------------------------------------------------------------------------
echo
echo "C. a German locale moves exactly the same money"

# End to end through the real credit path, not the quote library. The harness
# applies the locale and refuses to run if it is missing, so this cannot pass
# without de_DE having been active.
delta_under() {
    local loc="$1" ref="$2"
    sq "DELETE FROM crypto_credit_ledger WHERE processor_ref='$ref'" >/dev/null
    sq "DELETE FROM invoice_details WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$ref')" >/dev/null
    sq "DELETE FROM invoices        WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$ref')" >/dev/null
    sq "DELETE FROM payment_transaction WHERE transaction_id='$ref'" >/dev/null
    sq "UPDATE accounts SET balance=100.00000 WHERE id=$ACCOUNT" >/dev/null

    local before after
    before=$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")
    ( cd "$APP" && CRYPTO_GATEWAY_HARNESS=1 CRYPTO_GATEWAY_LOCALE="$loc" \
        php index.php "crypto_gateway/cryptoharness/credit/$ACCOUNT/12.50/$ref/debugoff" ) >/dev/null 2>&1
    after=$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")

    php -r 'echo bcsub($argv[1], $argv[2], 5);' "$after" "$before"
}

EN_DELTA=$(delta_under "en_US.UTF-8" "testslice4en")
DE_DELTA=$(delta_under "de_DE.UTF-8" "testslice4de")

# Paired positive: both must be the RIGHT number, not merely equal to each
# other. Two equally-broken runs would otherwise agree at 0.00000.
check "en_US balance delta" "$EN_DELTA" "12.50000"
check "de_DE balance delta" "$DE_DELTA" "12.50000"
check "the two deltas are identical" "$([ "$EN_DELTA" = "$DE_DELTA" ] && echo same || echo differ)" "same"

# And the harness really did refuse a locale it could not apply -- proving the
# guard that makes the above meaningful is itself working.
( cd "$APP" && CRYPTO_GATEWAY_HARNESS=1 CRYPTO_GATEWAY_LOCALE="xx_XX.UTF-8" \
    php index.php "crypto_gateway/cryptoharness/credit/$ACCOUNT/1.00/testslice4xx/debugoff" ) >/dev/null 2>&1
check "harness refuses an unavailable locale" "$?" "3"
check "  and credited nothing" \
    "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='testslice4xx'")" "0"

# ---------------------------------------------------------------------------
echo
echo "D. the account comes from the session, never from the request"

php -S "$HOST:$PORT" -t "$APP" > "$WORK/server.log" 2>&1 &
SRV_PID=$!
for i in $(seq 1 50); do
    curl -sS -o /dev/null "$PREFIX/cryptopay/index" 2>/dev/null && break
    sleep 0.2
done

BEFORE_ROWS=$(sq "SELECT COUNT(*) FROM crypto_payment")

# Unauthenticated, and shouting an account id at it.
CODE=$(curl -sS -o "$WORK/unauth.html" -w '%{http_code}' --max-time 20 \
    -X POST "$PREFIX/cryptopay/create" \
    --data "amount=25.00&accountid=$POSTPAID&account_id=$POSTPAID&id=$POSTPAID" 2>/dev/null || echo 000)

check "unauthenticated create is refused" \
    "$([ "$CODE" = "302" ] || [ "$CODE" = "303" ] && echo redirected || echo "$CODE")" "redirected"
check "  no payment row was created" \
    "$(sq "SELECT COUNT(*) FROM crypto_payment")" "$BEFORE_ROWS"
check "  and nothing was credited" \
    "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref LIKE 'pending%'")" "0"

# Paired positive: the server is up and serving this controller, so the refusal
# above is a guard and not a dead port.
check "the endpoint exists and is served" \
    "$(curl -sS -o /dev/null -w '%{http_code}' --max-time 20 "$PREFIX/cryptopay/index" 2>/dev/null)" "302"

# The stronger property, which no request-level test can establish: there is no
# code path that reads an account identifier from input at all.
SRC="$HERE/../web_interface/astpp/application/modules/crypto_gateway/controllers/cryptopay.php"
check "controller never reads an account from the request" \
    "$(grep -cE "input->(post|get|get_post)\s*\(\s*['\"](accountid|account_id|id|accountinfo)" "$SRC" || true)" "0"
check "controller reads its account from the session" \
    "$(grep -c "session->userdata('accountinfo')" "$SRC" || true)" "1"
check "controller re-reads the account from the database" \
    "$(grep -c "get_where('accounts'" "$SRC" || true)" "1"
check "the only request value used is the amount" \
    "$(grep -oE "input->post\('[a-z_]+'\)" "$SRC" | sort -u | tr '\n' ' ')" "input->post('amount') "

# Prepaid only, asserted against the refusal the controller performs.
check "postpaid fixture exists to be refused" \
    "$(sq "SELECT COUNT(*) FROM accounts WHERE id=$POSTPAID")" "1"
sq "UPDATE accounts SET posttoexternal=1 WHERE id=$POSTPAID" >/dev/null
check "  fixture is genuinely postpaid" \
    "$(sq "SELECT posttoexternal FROM accounts WHERE id=$POSTPAID")" "1"
check "controller refuses postpaid accounts" \
    "$(grep -c "posttoexternal'\] !== 0" "$SRC" || true)" "1"
sq "UPDATE accounts SET posttoexternal=0 WHERE id=$POSTPAID" >/dev/null

# ---------------------------------------------------------------------------
echo
echo "E. NOWPayments sandbox round trip"

NP_KEY="${NOWPAYMENTS_SANDBOX_API_KEY:-}"
NP_IPN="${NOWPAYMENTS_SANDBOX_IPN_SECRET:-}"
NP_CB="${CRYPTO_GATEWAY_PUBLIC_CALLBACK_URL:-}"

# Three states, not two. All-absent means "not configured", which is a skip.
# SOME-absent means someone configured this and got it wrong, which is a
# failure: silently skipping it would hide a typo'd variable name behind a
# clean-looking PASS.
NP_SET=0
[ -n "$NP_KEY" ] && NP_SET=$((NP_SET+1))
[ -n "$NP_IPN" ] && NP_SET=$((NP_SET+1))
[ -n "$NP_CB"  ] && NP_SET=$((NP_SET+1))

if [ "$NP_SET" -gt 0 ] && [ "$NP_SET" -lt 3 ]; then
    echo "  ---------------------------------------------------------------"
    echo "  PARTIALLY CONFIGURED -- $NP_SET of 3 sandbox variables are set."
    echo "    NOWPAYMENTS_SANDBOX_API_KEY     $([ -n "$NP_KEY" ] && echo set || echo MISSING)"
    echo "    NOWPAYMENTS_SANDBOX_IPN_SECRET  $([ -n "$NP_IPN" ] && echo set || echo MISSING)"
    echo "    CRYPTO_GATEWAY_PUBLIC_CALLBACK_URL  $([ -n "$NP_CB" ] && echo set || echo MISSING)"
    echo "  Treating this as a FAILURE rather than a skip: a half-configured"
    echo "  round trip is a mistake to surface, not a choice to respect."
    echo "  ---------------------------------------------------------------"
    FAILURES=$((FAILURES+1))
elif [ "$NP_SET" -eq 0 ]; then
    echo "  ---------------------------------------------------------------"
    echo "  NOT RUN. This needs two things I cannot obtain or decide alone:"
    echo
    echo "    NOWPAYMENTS_SANDBOX_API_KEY     from a sandbox account at"
    echo "    NOWPAYMENTS_SANDBOX_IPN_SECRET  account-sandbox.nowpayments.io"
    echo
    echo "    CRYPTO_GATEWAY_PUBLIC_CALLBACK_URL"
    echo "      A publicly reachable URL forwarding to this container. The"
    echo "      sandbox delivers real IPNs over the internet and cannot reach"
    echo "      127.0.0.1, so a tunnel is required -- which exposes a"
    echo "      development endpoint publicly. That is a decision to take"
    echo "      deliberately, not something to arrange quietly inside a test."
    echo "  ---------------------------------------------------------------"
    skip "success case"        "no credentials"
    skip "partially_paid case" "no credentials"
    skip "failed case"         "no credentials"
    skip "canonicalisation settled from a real delivery" "no credentials"
else
    echo "  credentials present -- running against api-sandbox.nowpayments.io"
    bash "$HERE/run_sandbox.sh" "$APP" "$NP_KEY" "$NP_IPN" "$NP_CB" || FAILURES=$((FAILURES+1))
fi

# ---------------------------------------------------------------------------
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
if [ "$FAILURES" -eq 0 ] && [ "$SKIPPED" -eq 0 ]; then echo "PASS (slice 4)"; exit 0; fi
if [ "$FAILURES" -eq 0 ]; then
    echo "PASS (slice 4) -- but $SKIPPED check(s) DID NOT RUN, see E above"
    exit 0
fi
echo "FAIL (slice 4): $FAILURES assertion(s), $SKIPPED not run"
exit 1
