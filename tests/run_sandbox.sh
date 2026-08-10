#!/usr/bin/env bash
#
# Crypto Gateway -- NOWPayments sandbox round trip.
#
# Real invoices, real IPN deliveries over the wire, no cryptocurrency. The
# sandbox's `case` parameter drives a payment through a scripted lifecycle,
# which is the only way to exercise settlement end to end without spending coin.
#
# ---------------------------------------------------------------------------
# THIS SCRIPT NEVER SKIPS.
# ---------------------------------------------------------------------------
#
# It is only invoked when credentials are present. From that point, anything
# that stops the round trip -- an unreachable sandbox, a rejected key, a
# callback that never arrives -- is a FAILURE, not a skip. The decision about
# whether to run lives in the caller; the decision about whether it worked lives
# here, and here there is no third answer.
#
# The distinction matters because the two look identical in a summary and mean
# opposite things: "we chose not to test this" versus "we tried to test this and
# could not".
#
# Usage: ./run_sandbox.sh <app-root> <api-key> <ipn-secret> <public-base-url>
#
set -u

APP="${1:-}"
API_KEY="${2:-}"
IPN_SECRET="${3:-}"
PUBLIC_BASE="${4:-}"

for v in APP API_KEY IPN_SECRET PUBLIC_BASE; do
    eval "val=\$$v"
    [ -n "$val" ] || { echo "  FAIL  run_sandbox.sh called without $v" >&2; exit 1; }
done

API="https://api-sandbox.nowpayments.io/v1"
PORT=8000
HOST=0.0.0.0
CB_PATH="/index.php/crypto_gateway/cryptowebhook/nowpayments"

# The caller supplies a BASE url and we append the path, so a trailing slash or
# a half-remembered path cannot silently produce a callback URL that the
# processor accepts and we never serve.
PUBLIC_BASE="${PUBLIC_BASE%/}"
CALLBACK="${PUBLIC_BASE}${CB_PATH}"

ACCOUNT=9001
START_BALANCE="100.00000"
AMOUNT="25.00"
WORK="$(mktemp -d)"
PROBE="$WORK/probe.jsonl"

FAILURES=0
check() {
    if [ "$2" = "$3" ]; then printf '  ok    %-52s %s\n' "$1" "$2"
    else printf '  FAIL  %-52s got=%s want=%s\n' "$1" "$2" "$3"; FAILURES=$((FAILURES+1)); fi
}
fail() { printf '  FAIL  %s\n' "$1"; FAILURES=$((FAILURES+1)); }

sq() { mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }

cleanup() { [ -n "${SRV_PID:-}" ] && kill "$SRV_PID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT

echo "  --------------------------------------------------------------"
echo "  NOWPayments sandbox round trip"
echo "  api      = $API"
echo "  callback = $CALLBACK"
echo "  --------------------------------------------------------------"

# ---------------------------------------------------------------------------
# 0. The sandbox must be reachable AND must accept this key. Both are hard
#    failures: a test that cannot authenticate has not passed.
# ---------------------------------------------------------------------------

STATUS_CODE=$(curl -sS --max-time 25 -o "$WORK/status.json" -w '%{http_code}' "$API/status" 2>/dev/null || echo 000)
check "sandbox reachable" "$STATUS_CODE" "200"
if [ "$STATUS_CODE" != "200" ]; then
    fail "cannot reach the sandbox; the round trip has NOT been tested"
    echo "  FAIL (sandbox): $FAILURES"; exit 1
fi

# NEGATIVE CONTROL FIRST. "Our key returns 200" proves authentication only if
# the endpoint actually authenticates. On the LIVE host /v1/currencies is
# unauthenticated -- it answers 200 with no key at all -- so checking our key
# against it there would pass for any string whatsoever. Proving a deliberately
# invalid key is refused is what makes the positive result mean something.
BOGUS_CODE=$(curl -sS --max-time 25 -o /dev/null -w '%{http_code}' \
    -H "x-api-key: DEFINITELY-NOT-A-VALID-KEY" "$API/currencies" 2>/dev/null || echo 000)
check "sandbox rejects an invalid key (control)" "$BOGUS_CODE" "403"
if [ "$BOGUS_CODE" = "200" ]; then
    fail "this endpoint accepts anything, so it cannot verify our key; the auth check below is meaningless"
    echo "  FAIL (sandbox): $FAILURES"; exit 1
fi

AUTH_CODE=$(curl -sS --max-time 25 -o "$WORK/auth.json" -w '%{http_code}' \
    -H "x-api-key: $API_KEY" "$API/currencies" 2>/dev/null || echo 000)
check "sandbox accepts the API key" "$AUTH_CODE" "200"
if [ "$AUTH_CODE" != "200" ]; then
    echo "  ------------------------------------------------------------"
    echo "  The key was REJECTED by the sandbox. Response:"
    sed 's/^/    /' "$WORK/auth.json" | head -3
    echo
    echo "  A key that works against api.nowpayments.io but not"
    echo "  api-sandbox.nowpayments.io is a LIVE key. The sandbox is a"
    echo "  separate account with separate credentials; register one at"
    echo "  https://account-sandbox.nowpayments.io and use that key here."
    echo "  Do NOT substitute the live key: the live API has no 'case'"
    echo "  parameter, so this test cannot do its job there, and creating"
    echo "  payments against it costs real money."
    echo "  ------------------------------------------------------------"
    echo "  FAIL (sandbox): $FAILURES"; exit 1
fi

# ---------------------------------------------------------------------------
# 1. Configure the deployment to use the sandbox adapter.
# ---------------------------------------------------------------------------

sq "UPDATE \`system\` SET value='nowpayments' WHERE name='crypto_processor'"
sq "UPDATE \`system\` SET value='$IPN_SECRET' WHERE name='crypto_webhook_secret'"
sq "UPDATE \`system\` SET value='$API_KEY'    WHERE name='crypto_nowpayments_api_key'"

# NOWPayments publishes no per-transaction confirmation data, so nothing it
# reports can ever satisfy chain evidence. Crediting therefore requires the
# attestation opt-in -- which is exactly the trade-off this processor forces,
# and the reason it is a sandbox rather than a production choice.
sq "UPDATE \`system\` SET value='1' WHERE name='crypto_accept_attestation'"

# Without this the factory builds an adapter pointed at the LIVE API while
# holding a sandbox key: fetch_state throws 403 INVALID_API_KEY, no payment is
# ever evaluated, and the "not credited" assertions pass for the wrong reason.
sq "UPDATE \`system\` SET value='1' WHERE name='crypto_sandbox'"

check "processor configured" "$(sq "SELECT value FROM \`system\` WHERE name='crypto_processor'")" "nowpayments"
check "attestation opt-in on for this run" \
    "$(sq "SELECT value FROM \`system\` WHERE name='crypto_accept_attestation'")" "1"

# ---------------------------------------------------------------------------
# 2. Serve the webhook where the tunnel points.
# ---------------------------------------------------------------------------

CRYPTO_GATEWAY_HARNESS=1 CRYPTO_GATEWAY_PROBE="$PROBE" \
    php -S "$HOST:$PORT" -t "$APP" > "$WORK/server.log" 2>&1 &
SRV_PID=$!
# Assert the local server came up, rather than falling out of the loop either
# way. A server that failed to bind produces exactly the same symptom as a
# broken tunnel -- a timeout from the public URL -- and blaming the tunnel for
# our own dead process would send someone debugging the wrong machine.
LOCAL_UP=0
for i in $(seq 1 50); do
    if curl -sS -o /dev/null "http://127.0.0.1:$PORT$CB_PATH" 2>/dev/null; then LOCAL_UP=1; break; fi
    sleep 0.2
done
check "local webhook server is listening on $PORT" "$LOCAL_UP" "1"
if [ "$LOCAL_UP" != "1" ]; then
    echo "  ------------------------------------------------------------"
    echo "  php -S did not bind. Server log:"
    sed 's/^/    /' "$WORK/server.log" 2>/dev/null | head -5
    echo "  Something else is probably holding the port. Note this image has"
    echo "  no procps, so pkill is unavailable; kill by scanning /proc."
    echo "  ------------------------------------------------------------"
    echo "  FAIL (sandbox): $FAILURES"; exit 1
fi

# The tunnel must actually reach us. Without this, a callback that never arrives
# is indistinguishable from a processor that never sent one.
#
# RETRIED, because localtunnel is genuinely flaky: it answered 408 once here
# while every other path was healthy, and answered 200 on the same URL moments
# later. One flake must not abort a run that is otherwise fine -- but repeated
# failure is still fatal, because proceeding without a reachable callback would
# make every assertion below meaningless.
LOOP=000
for attempt in 1 2 3 4 5; do
    LOOP=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 25 -X POST "$CALLBACK" -d '{}' 2>/dev/null || echo 000)
    [ "$LOOP" = "200" ] && break
    echo "        tunnel attempt $attempt returned $LOOP; retrying"
    sleep 5
done
check "public URL reaches this container" "$LOOP" "200"
if [ "$LOOP" != "200" ]; then
    fail "the tunnel did not reach us in 5 attempts; IPNs cannot arrive and nothing below is meaningful"
    echo "  FAIL (sandbox): $FAILURES"; exit 1
fi

# ---------------------------------------------------------------------------
# 3. One scripted payment per case.
# ---------------------------------------------------------------------------

# Two calls, not one. `case` is REJECTED on /v1/invoice:
#
#   POST /v1/invoice  ->  400 INVALID_REQUEST_PARAMS "case is not allowed"
#
# An invoice is only an offer. The scripted lifecycle belongs to the payment
# made against it, so the harness creates the invoice through the adapter (the
# production path) and then creates the payment itself with `case` (a
# sandbox-only affordance that has no business living in the adapter).
#
# This also sidesteps, deliberately and visibly, the modelling problem the live
# API exposed: create_charge can only return the INVOICE id, while the IPN and
# GET /v1/payment/{id} both key on the PAYMENT id, which does not exist until a
# coin is chosen. Here the harness knows both, so it stores the payment id and
# the round trip proceeds. Production cannot do that, and the fix is still an
# open decision -- see DECISIONS.md. Nothing below should be read as having
# settled it.
run_case() {
    local case_name="$1" want_credit="$2" label="$3"
    local order_ref="sbx$(date +%s)$RANDOM"

    : > "$PROBE"
    sq "DELETE FROM crypto_webhook_event"
    sq "DELETE FROM crypto_credit_ledger WHERE processor_ref LIKE 'sbx%'"
    sq "DELETE FROM crypto_payment WHERE order_ref LIKE 'sbx%'"
    sq "UPDATE accounts SET balance=$START_BALANCE WHERE id=$ACCOUNT"

    # --- 1. the invoice, through the adapter's own create_charge -----------
    local inv_json
    inv_json=$(CG_KEY="$API_KEY" CG_ORDER="$order_ref" CG_CB="$CALLBACK" CG_AMT="$AMOUNT" php -r '
define("BASEPATH", __DIR__);
require_once "/var/www/html/astpp/addons/Community/crypto_gateway/web_interface/astpp/application/modules/crypto_gateway/libraries/Nowpayments_processor.php";
$p = new Nowpayments_processor(array("api_key" => getenv("CG_KEY"), "secret" => "x", "sandbox" => true, "fee_paid_by_user" => true));
$r = new Crypto_charge_request();
$r->order_ref      = getenv("CG_ORDER");
$r->quoted_amount  = getenv("CG_AMT");
$r->quote_currency = "EUR";
$r->return_url     = "https://example.invalid/done";
$r->ipn_url        = getenv("CG_CB");
try { echo json_encode($p->create_charge($r)); }
catch (Crypto_processor_error $e) { echo json_encode(array("error" => $e->getMessage())); }
' 2>/dev/null)

    local iid
    iid=$(printf '%s' "$inv_json" | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["processor_ref"] ?? "";')
    check "[$label] adapter created the invoice" "$([ -n "$iid" ] && echo yes || echo no)" "yes"
    if [ -z "$iid" ]; then
        printf '        %s\n' "$(printf '%s' "$inv_json" | head -c 200)"
        return
    fi

    # Fee bearer, proven against the REAL endpoint, not a canned transport.
    # The response must echo both flags true: is_fee_paid_by_user shifts
    # NOWPayments' service/network fees onto the payer, and their API ties it
    # to fixed-rate mode. An offline probe cannot prove the sandbox ACCEPTS
    # these parameters on /v1/invoice -- exactly the lesson `case` taught us
    # on this same endpoint.
    local fee_flags
    fee_flags=$(printf '%s' "$inv_json" | php -r '
        $j = json_decode(stream_get_contents(STDIN), true);
        $r = isset($j["raw"]) ? $j["raw"] : array();
        $u = isset($r["is_fee_paid_by_user"]) && $r["is_fee_paid_by_user"] === true;
        $f = isset($r["is_fixed_rate"]) && $r["is_fixed_rate"] === true;
        echo ($u ? "user" : "merchant") . "/" . ($f ? "fixed" : "float");')
    check "[$label] invoice: fees on payer, rate fixed" "$fee_flags" "user/fixed"

    # --- 2. the payment, with the scripted case ---------------------------
    local pay_http
    pay_http=$(curl -sS --max-time 30 -o "$WORK/pay_$case_name.json" -w '%{http_code}' \
        -H "x-api-key: $API_KEY" -H "Content-Type: application/json" \
        -d "{\"iid\":$iid,\"pay_currency\":\"btc\",\"case\":\"$case_name\"}" \
        "$API/invoice-payment" 2>/dev/null || echo 000)
    check "[$label] scripted payment created" "$pay_http" "201"
    if [ "$pay_http" != "201" ]; then
        sed 's/^/        /' "$WORK/pay_$case_name.json" | head -2
        return
    fi

    local payment_id
    payment_id=$(php -r '$j=json_decode(file_get_contents($argv[1]),true); echo $j["payment_id"] ?? "";' "$WORK/pay_$case_name.json")
    check "[$label] payment id returned" "$([ -n "$payment_id" ] && echo yes || echo no)" "yes"
    [ -n "$payment_id" ] || return

    # Our record, keyed on the payment id because that is what the IPN carries.
    sq "INSERT INTO crypto_payment
          (accountid, reseller_id, processor, processor_ref, order_ref,
           requested_amount, markup_amount, offset_amount, quoted_amount,
           quote_currency, base_currency, account_currency, status,
           created_at, updated_at)
        VALUES ($ACCOUNT,0,'nowpayments','$iid','$order_ref',
                $AMOUNT,0,0,$AMOUNT,'EUR','USD','USD','OPEN',NOW(),NOW())" >/dev/null

    # --- 3. wait for a real delivery --------------------------------------
    local waited=0 events=0
    while [ "$waited" -lt 180 ]; do
        events=$(sq "SELECT COUNT(*) FROM crypto_webhook_event")
        [ "${events:-0}" -gt 0 ] && break
        sleep 3; waited=$((waited+3))
    done

    check "[$label] IPN actually arrived" "$([ "${events:-0}" -gt 0 ] && echo yes || echo no)" "yes"
    if [ "${events:-0}" -eq 0 ]; then
        fail "[$label] no callback within ${waited}s -- untested, not passed"
        return
    fi
    echo "        first delivery after ${waited}s; waiting for the rest of the lifecycle"
    sleep 20

    local verified credited balance statuses
    verified=$(sq "SELECT MAX(verified) FROM crypto_webhook_event")
    credited=$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$iid'")
    balance=$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")
    statuses=$(sq "SELECT GROUP_CONCAT(DISTINCT outcome) FROM crypto_webhook_event")

    echo "        deliveries=$(sq "SELECT COUNT(*) FROM crypto_webhook_event")  outcomes=$statuses"

    check "[$label] signature verified" "$verified" "1"

    # PAIRED POSITIVE, and the reason this exists is instructive.
    #
    # "credited exactly once = 0" passed for partially_paid and failed while the
    # adapter was throwing 403 INVALID_API_KEY on every fetch_state -- it had no
    # sandbox flag and was calling the LIVE API. Nothing was credited because
    # nothing was ever evaluated, and the assertion could not tell the
    # difference. It would have passed against a completely broken adapter.
    #
    # 'received' is the outcome written at capture, before anything is decided.
    # A delivery still sitting at 'received' means the request died between
    # verification and a verdict, which is not a result.
    check "[$label] reached a verdict (not stuck at capture)" \
        "$([ "$statuses" = "received" ] && echo "STUCK" || echo "decided")" "decided"

    check "[$label] credited exactly once" "$credited" "$want_credit"

    if [ "$want_credit" = "1" ]; then
        check "[$label] balance moved by the requested amount" \
            "$balance" "$(php -r 'echo bcadd($argv[1],$argv[2],5);' "$START_BALANCE" "$AMOUNT")"
        check "[$label] recorded as attestation, not chain evidence" \
            "$(sq "SELECT transaction_details LIKE '%PROCESSOR_ATTESTATION%' FROM payment_transaction WHERE transaction_id='$iid' LIMIT 1")" "1"
    else
        check "[$label] balance unmoved" "$balance" "$START_BALANCE"
    fi
}

run_case success        1 "success"
run_case partially_paid 0 "partially_paid"
run_case failed         0 "failed"

# ---------------------------------------------------------------------------
# 4. Settle the canonicalisation question from a real delivery.
# ---------------------------------------------------------------------------

echo
echo "  canonicalisation, decided by a delivery rather than by their docs:"

CANON=$(sq "SELECT COUNT(*) FROM crypto_webhook_event WHERE verified=1")
if [ "${CANON:-0}" -eq 0 ]; then
    fail "no verified delivery to decide canonicalisation from"
else
    sq "SELECT id FROM crypto_webhook_event WHERE verified=1 ORDER BY id DESC LIMIT 1" > "$WORK/eid"
    EID=$(cat "$WORK/eid")
    sq "SELECT raw_body FROM crypto_webhook_event WHERE id=$EID" > "$WORK/raw.bin"
    sq "SELECT signature_value FROM crypto_webhook_event WHERE id=$EID" > "$WORK/sig.txt"

    WHICH=$(php -r '
        $raw = file_get_contents($argv[1]);
        $sig = strtolower(trim(file_get_contents($argv[2])));
        $sec = $argv[3];
        $body = json_decode($raw, true);
        if (!is_array($body)) { echo "unparseable"; exit; }
        $shallow = $body; ksort($shallow);
        $deepf = function ($a) use (&$deepf) {
            if (!is_array($a)) return $a;
            $isList = array_keys($a) === range(0, count($a) - 1);
            if (!$isList) ksort($a);
            foreach ($a as $k => $v) $a[$k] = $deepf($v);
            return $a;
        };
        $deep = $deepf($body);
        $s = strtolower(hash_hmac("sha512", json_encode($shallow, JSON_UNESCAPED_SLASHES), $sec));
        $d = strtolower(hash_hmac("sha512", json_encode($deep, JSON_UNESCAPED_SLASHES), $sec));
        $hits = array();
        if (hash_equals($s, $sig)) $hits[] = "shallow";
        if (hash_equals($d, $sig)) $hits[] = "deep";
        echo empty($hits) ? "neither" : implode("+", $hits);
    ' "$WORK/raw.bin" "$WORK/sig.txt" "$IPN_SECRET")

    echo "    matched: $WHICH"
    case "$WHICH" in
        neither) fail "neither canonicalisation reproduces the signature -- the adapter is accepting it for a reason we do not understand" ;;
        unparseable) fail "captured body did not parse as JSON" ;;
        "shallow+deep")
            echo "    Both match, which means this delivery does NOT discriminate them:"
            echo "    NOWPayments sent the body already deep-sorted, so shallow and deep"
            echo "    canonicalisation produce identical bytes. Keep sort_mode=both."
            echo "    Pinning either would be betting on a distinction no observed"
            echo "    payload has tested. Revisit only if a delivery ever arrives"
            echo "    unsorted -- that is the payload that would decide it." ;;
        *)  echo "    Exactly one matched, so this payload DOES discriminate them."
            echo "    -> record it in DECISIONS.md and pin sort_mode to that one." ;;
    esac
fi

# Leave the deployment safe regardless of outcome.
sq "UPDATE \`system\` SET value='0' WHERE name='crypto_accept_attestation'"
sq "UPDATE \`system\` SET value='0' WHERE name='crypto_sandbox'"
sq "UPDATE \`system\` SET value='stub' WHERE name='crypto_processor'"

echo
if [ "$FAILURES" -eq 0 ]; then echo "  PASS (sandbox round trip)"; exit 0; fi
echo "  FAIL (sandbox round trip): $FAILURES assertion(s)"; exit 1
