#!/usr/bin/env bash
#
# Crypto Gateway -- slice 12: the processor-FAILS-at-quote-time path.
#
# Every earlier test assumed create_charge succeeds. The real server proved
# what happens when it does not (a 403 INVALID_API_KEY because crypto_sandbox
# was 0 while a sandbox key was set): the crypto_payment row, written before the
# API call, was left OPEN forever; three failures ate all three pending slots
# and locked the customer out for 48h; the cap count and the pending list
# disagreed; and the real cause vanished because application/logs did not exist.
#
# Runs INSIDE the php container. Parts:
#   A. Extension audit (ext_audit_probe.php): the add-on calls nothing from an
#      undeclared extension. This is the bcmath bug's own regression guard.
#   B. A failed create_charge marks its row FAILED immediately -- not OPEN --
#      records the real cause in review_reason, and releases the slot.
#   C. The cap and the pending list agree, row for row (paired positive: three
#      SUCCESSFUL top-ups block the fourth AND are all visible/cancellable).
#   D. The admin Crypto Payments grid shows the FAILED rows with their cause --
#      detection reaches eyes.
#
# Usage: ./run_slice12.sh <app-root>
#
set -u

APP="${1:-/var/www/html/astpp}"
[ -f "$APP/index.php" ] || { echo "error: $APP/index.php not found" >&2; exit 64; }

HERE="$(cd "$(dirname "$0")" && pwd)"
MODULE="$APP/application/modules/crypto_gateway"
CONF="/var/lib/astpp/astpp-config.conf"
PORT=8154
HOST=127.0.0.1
BASE="http://$HOST:$PORT/index.php"
UA="crypto-slice12/1.0"

ADMIN_ID=1;   ADMIN_USER="admin";      ADMIN_PASS='S12#Admin9'
CUST_ID=9001; CUST_USER="CRYPTOTEST1"; CUST_PASS='S12#Cust9'
FAIL_MSG='http_status_403: {"statusCode":403,"code":"INVALID_API_KEY","message":"Invalid api key"}'

WORK="$(mktemp -d)"
FAIL=0
pass() { printf '  ok    %-54s %s\n' "$1" "${2:-}"; }
bad()  { printf '  FAIL  %-54s %s\n' "$1" "${2:-}"; FAIL=$((FAIL+1)); }
sq()  { mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }
esc() { printf '%s' "$1" | sed "s/'/''/g"; }
enc() { php -r '$c=parse_ini_file($argv[2]);echo str_replace(["+","/","="],["-","\$",""],base64_encode(openssl_encrypt($argv[1],"BF-ECB",$c["PRIVATE_KEY"],OPENSSL_RAW_DATA,false)));' "$1" "$CONF"; }

ADMIN_PW_ORIG="$(sq "SELECT password FROM accounts WHERE id=$ADMIN_ID")"
CUST_PW_ORIG="$(sq "SELECT password FROM accounts WHERE id=$CUST_ID")"
cleanup() {
    [ -n "${SRV_PID:-}" ] && kill "$SRV_PID" 2>/dev/null
    sq "UPDATE accounts SET password='$(esc "$ADMIN_PW_ORIG")' WHERE id=$ADMIN_ID"
    sq "UPDATE accounts SET password='$(esc "$CUST_PW_ORIG")'  WHERE id=$CUST_ID"
    sq "DELETE FROM crypto_payment WHERE accountid=$CUST_ID AND order_ref LIKE '%'"
    rm -rf "$WORK"
}
trap cleanup EXIT

echo "=============================================================="
echo " slice 12 | processor-fails-at-quote-time"
echo "=============================================================="

# ---------------------------------------------------------------------------
# Part A -- extension audit
# ---------------------------------------------------------------------------
echo
echo "A. extension dependency audit"
if php "$HERE/ext_audit_probe.php" "$MODULE" "$MODULE/libraries/Crypto_processor_factory.php"; then
    pass "ext_audit_probe" "no undeclared extension dependency"
else
    bad "ext_audit_probe" "an undeclared extension dependency is present"
fi

# ---------------------------------------------------------------------------
# Fixture + helpers
# ---------------------------------------------------------------------------
sq "UPDATE accounts SET password='$(enc "$ADMIN_PASS")' WHERE id=$ADMIN_ID"
sq "UPDATE accounts SET password='$(enc "$CUST_PASS")'  WHERE id=$CUST_ID"
sq "UPDATE accounts SET posttoexternal=0, status=0, deleted=0 WHERE id=$CUST_ID"
sq "UPDATE \`system\` SET value='stub'        WHERE name='crypto_processor'"
sq "UPDATE \`system\` SET value='s12-secret'  WHERE name='crypto_webhook_secret'"
clean_rows() { sq "DELETE FROM crypto_payment WHERE accountid=$CUST_ID"; }

login() { curl -s -A "$UA" -c "$1" -o /dev/null \
    --data-urlencode "username=$2" --data-urlencode "password=$3" "$BASE/login/login"; }

# POST a top-up; echo the error code from the redirect (empty on success).
topup() {  # jar amount
    local loc; loc=$(curl -s -A "$UA" -b "$1" -o /dev/null -w '%{redirect_url}' \
        --data-urlencode "amount=$2" "$BASE/crypto_gateway/cryptopay/create")
    case "$loc" in
        *error=*) printf '%s' "${loc##*error=}";;   # the _fail() reason
        *)        printf 'OK';;                      # redirected to processor
    esac
}
# Count the actionable rows the customer's pending list actually shows (each
# OPEN row renders a Cancel action). This is what the customer sees.
pending_shows() {  # jar   -- count actionable rows (each OPEN row has a Cancel).
    # The grid feed is JSON, which escapes the slash (pending_cancel\/...), so
    # match the action name without it.
    curl -s -A "$UA" -b "$1" "$BASE/crypto_gateway/pending_json?rp=100&page=1" \
        | grep -o 'pending_cancel' | wc -l | tr -d ' '
}

start_server() {  # extra-env-or-empty
    [ -n "${SRV_PID:-}" ] && kill "$SRV_PID" 2>/dev/null
    CRYPTO_GATEWAY_HARNESS=1 CRYPTO_GATEWAY_STUB_CREATE_FAIL="$1" \
        php -S "$HOST:$PORT" -t "$APP" > "$WORK/srv.log" 2>&1 &
    SRV_PID=$!
    for i in $(seq 1 50); do
        curl -sS -o /dev/null "$BASE/login/login" 2>/dev/null && return 0
        sleep 0.2
    done
    echo "server did not start" >&2; cat "$WORK/srv.log" >&2; exit 1
}

# ===========================================================================
# Part B -- failed create_charge does not strand an OPEN row
# ===========================================================================
echo
echo "B. a failed create_charge -> FAILED row, cause recorded, slot released"
start_server "$FAIL_MSG"
JC="$WORK/cust.jar"; login "$JC" "$CUST_USER" "$CUST_PASS"
clean_rows

for n in 1 2 3; do
    r=$(topup "$JC" 25)
    [ "$r" = "processor_unavailable" ] && pass "attempt $n fails as processor_unavailable" \
                                       || bad "attempt $n wrong outcome" "got '$r'"
done

TOT=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$CUST_ID")
OPEN=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$CUST_ID AND status='OPEN'")
FAILED=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$CUST_ID AND status='FAILED'")
WITHREASON=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$CUST_ID AND status='FAILED' AND review_reason LIKE 'create_charge_failed:%INVALID_API_KEY%'")
KEYCLEARED=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$CUST_ID AND status='FAILED' AND collision_key IS NULL")

[ "$TOT" = "3" ]        && pass "three rows written"                 || bad "row count" "got $TOT want 3"
[ "$OPEN" = "0" ]       && pass "NONE left OPEN (the stranded-row bug)" || bad "rows left OPEN" "got $OPEN want 0"
[ "$FAILED" = "3" ]     && pass "all three marked FAILED"            || bad "FAILED count" "got $FAILED want 3"
[ "$WITHREASON" = "3" ] && pass "real cause recorded in review_reason" || bad "review_reason" "got $WITHREASON/3 with INVALID_API_KEY"
[ "$KEYCLEARED" = "3" ] && pass "collision_key released on all"      || bad "collision_key" "got $KEYCLEARED/3 cleared"

# The cap must be free -- failed rows do not hold a slot.
OPENCAP=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$CUST_ID AND status='OPEN'")
[ "$OPENCAP" = "0" ] && pass "cap is free after 3 failures (count_open=0)" || bad "cap not free" "open=$OPENCAP"
r4=$(topup "$JC" 25)
[ "$r4" = "processor_unavailable" ] && pass "4th attempt still tries (not cap-blocked)" \
                                    || bad "4th attempt blocked/other" "got '$r4'"
# The customer's pending list shows nothing pending (agrees with the free cap).
SHOWN=$(pending_shows "$JC")
[ "$SHOWN" = "0" ] && pass "pending list shows 0 (agrees with cap)" || bad "pending list not empty" "shows $SHOWN"

# ===========================================================================
# Part D -- the FAILED rows reach the admin's eyes
# ===========================================================================
echo
echo "D. admin Crypto Payments grid shows the FAILED rows + cause"
JA="$WORK/admin.jar"; login "$JA" "$ADMIN_USER" "$ADMIN_PASS"
GRID=$(curl -s -A "$UA" -b "$JA" "$BASE/crypto_gateway/payments_json?rp=100&page=1")
echo "$GRID" | grep -q "FAILED"          && pass "grid contains FAILED rows"        || bad "grid missing FAILED"
echo "$GRID" | grep -q "INVALID_API_KEY" && pass "grid shows the real cause"        || bad "grid missing cause"
echo "$GRID" | grep -q "NEEDS REVIEW"    && pass "flagged NEEDS REVIEW for the admin" || bad "not flagged for review"

# ===========================================================================
# Part C -- cap and list agree (paired positive: SUCCESSFUL top-ups)
# ===========================================================================
echo
echo "C. cap and pending list agree, row for row (success path)"
start_server ""            # no failure injection: create_charge succeeds
login "$JC" "$CUST_USER" "$CUST_PASS"
clean_rows

for n in 1 2 3; do
    r=$(topup "$JC" $((25 + n)))   # distinct amounts avoid the collision re-roll
    [ "$r" = "OK" ] && pass "top-up $n opens (redirect to processor)" || bad "top-up $n did not open" "got '$r'"
done

OPEN3=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$CUST_ID AND status='OPEN'")
SHOWN3=$(pending_shows "$JC")
[ "$OPEN3" = "3" ]  && pass "cap count = 3 open"                 || bad "open count" "got $OPEN3 want 3"
[ "$SHOWN3" = "3" ] && pass "pending list shows the SAME 3"      || bad "list disagrees with cap" "list=$SHOWN3 cap=$OPEN3"
[ "$OPEN3" = "$SHOWN3" ] && pass "cap and list agree row-for-row" || bad "cap/list mismatch" "cap=$OPEN3 list=$SHOWN3"

r4=$(topup "$JC" 40)
[ "$r4" = "too_many_pending" ] && pass "4th top-up blocked by the cap" || bad "cap did not block" "got '$r4'"
SHOWN_AFTER=$(pending_shows "$JC")
[ "$SHOWN_AFTER" = "3" ] && pass "blocked customer SEES the 3 blocking rows (each cancellable)" \
                         || bad "blocking rows invisible" "shows $SHOWN_AFTER"

# ---------------------------------------------------------------------------
if [ "${CRYPTO_GATEWAY_CANARY:-}" = "1" ]; then
    bad "CANARY" "canary armed -- this failure is expected and required"
fi

echo
echo "=============================================================="
if [ "$FAIL" -eq 0 ]; then echo " slice 12 PASS -- the failure path is covered"; exit 0; fi
echo " slice 12 FAIL -- $FAIL check(s) failed"; exit 1
