#!/usr/bin/env bash
#
# Crypto Gateway -- slice 11: access-control gate.
#
# For every controller and public method this add-on ships, as each of
# anonymous / customer(0) / provider(3) / reseller(1) / sub-admin(2) /
# super-admin(-1): what happens over a real HTTP request? Ten slices, a security
# pass and an audit all checked LOGIC; none logged in as the wrong role and
# tried a URL, and two access-control holes turned up the first time one did.
# This makes the check a repeatable gate.
#
# Runs INSIDE the php container. Prints a status matrix, then asserts the
# invariants the matrix must satisfy plus three probes a matrix cannot settle:
#
#   A. cryptoharness is inert over HTTP -- names setpassword/setbalance/credit
#      with real arguments and proves nothing changes.
#   B. cryptoreconcile/run requires the installer-generated shared secret over
#      HTTP (constant-time), and is CLI-exempt.
#   C. IDOR -- 9001 cannot resume or cancel 9002's pending top-up.
#
# The design rule these enforce (from finding F1): NEVER trust ASTPP's menu ACL
# for the who-check -- permission.php:75 uses assignment where it means
# comparison and fails open for resellers on every install. Every controller
# states its own positive role requirement; the admin surface is super-admin
# only.
#
# Usage: ./run_access_review.sh <app-root>
#
set -u

APP="${1:-/var/www/html/astpp}"
[ -f "$APP/index.php" ] || { echo "error: $APP/index.php not found" >&2; exit 64; }

CONF="/var/lib/astpp/astpp-config.conf"
PORT=8153
HOST=127.0.0.1
BASE="http://$HOST:$PORT/index.php"
UA="crypto-access-review/1.0"

WORK="$(mktemp -d)"
SRVLOG="$WORK/server.log"

ADMIN_ID=1;   ADMIN_USER="admin";      ADMIN_PASS='Rev#Admin9'
CUST_ID=9001; CUST_USER="CRYPTOTEST1"; CUST_PASS='Rev#Cust9'
CUS2_ID=9002; CUS2_USER="CRYPTOTEST2"; CUS2_PASS='Rev#Cus29'
RSLR_ID=9101; RSLR_USER="REVRESELLER"; RSLR_PASS='Rev#Rslr9'
SUBA_ID=9102; SUBA_USER="REVSUBADMIN"; SUBA_PASS='Rev#Suba9'

FAIL=0
pass() { printf '  ok    %-56s %s\n' "$1" "${2:-}"; }
fail() { printf '  FAIL  %-56s %s\n' "$1" "${2:-}"; FAIL=$((FAIL+1)); }

sq()  { mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }
esc() { printf '%s' "$1" | sed "s/'/''/g"; }
enc() {
    php -r '
        $cfg = parse_ini_file($argv[2]);
        $c = openssl_encrypt($argv[1], "BF-ECB", $cfg["PRIVATE_KEY"], OPENSSL_RAW_DATA, false);
        echo str_replace(["+","/","="], ["-","\$",""], base64_encode($c));
    ' "$1" "$CONF"
}

ADMIN_PW_ORIG="$(sq "SELECT password FROM accounts WHERE id=$ADMIN_ID")"
CUST_PW_ORIG="$(sq "SELECT password FROM accounts WHERE id=$CUST_ID")"
CUS2_PW_ORIG="$(sq "SELECT password FROM accounts WHERE id=$CUS2_ID")"
CUST_BAL_ORIG="$(sq "SELECT balance FROM accounts WHERE id=$CUST_ID")"

cleanup() {
    [ -n "${SRV_PID:-}" ] && kill "$SRV_PID" 2>/dev/null
    sq "UPDATE accounts SET password='$(esc "$ADMIN_PW_ORIG")' WHERE id=$ADMIN_ID"
    sq "UPDATE accounts SET password='$(esc "$CUST_PW_ORIG")'  WHERE id=$CUST_ID"
    sq "UPDATE accounts SET password='$(esc "$CUS2_PW_ORIG")'  WHERE id=$CUS2_ID"
    sq "UPDATE accounts SET balance='$(esc "$CUST_BAL_ORIG")'  WHERE id=$CUST_ID"
    sq "DELETE FROM accounts WHERE id IN ($RSLR_ID,$SUBA_ID)"
    sq "DELETE FROM crypto_payment WHERE order_ref LIKE 'rev-idor-%'"
    rm -rf "$WORK"
}
trap cleanup EXIT

echo "=============================================================="
echo " slice 11 | access-control gate"
echo "=============================================================="

# --- fixture ---------------------------------------------------------------
make_role() {  # id number type
    sq "CREATE TEMPORARY TABLE t AS SELECT * FROM accounts WHERE id=$ADMIN_ID;
        UPDATE t SET id=$1, number='$2', type=$3, reseller_id=0, status=0, deleted=0,
               email='$2@example.invalid';
        DELETE FROM accounts WHERE id=$1;
        INSERT INTO accounts SELECT * FROM t;
        DROP TEMPORARY TABLE t;"
}
make_role "$RSLR_ID" "$RSLR_USER" 1
make_role "$SUBA_ID" "$SUBA_USER" 2
sq "UPDATE accounts SET password='$(enc "$ADMIN_PASS")' WHERE id=$ADMIN_ID"
sq "UPDATE accounts SET password='$(enc "$CUST_PASS")'  WHERE id=$CUST_ID"
sq "UPDATE accounts SET password='$(enc "$CUS2_PASS")'  WHERE id=$CUS2_ID"
sq "UPDATE accounts SET password='$(enc "$RSLR_PASS")'  WHERE id=$RSLR_ID"
sq "UPDATE accounts SET password='$(enc "$SUBA_PASS")'  WHERE id=$SUBA_ID"
sq "UPDATE \`system\` SET value='stub' WHERE name='crypto_processor'"

# --- server + logins -------------------------------------------------------
CRYPTO_GATEWAY_HARNESS=1 php -S "$HOST:$PORT" -t "$APP" > "$SRVLOG" 2>&1 &
SRV_PID=$!
for i in $(seq 1 50); do
    curl -sS -o /dev/null "$BASE/login/login" 2>/dev/null && break
    sleep 0.2; [ "$i" = "50" ] && { echo "server did not start" >&2; cat "$SRVLOG" >&2; exit 1; }
done

login() { curl -s -A "$UA" -c "$1" -o /dev/null \
    --data-urlencode "username=$2" --data-urlencode "password=$3" "$BASE/login/login"; }
J_CUST="$WORK/cust.jar"; login "$J_CUST" "$CUST_USER" "$CUST_PASS"
J_CUS2="$WORK/cus2.jar"; login "$J_CUS2" "$CUS2_USER" "$CUS2_PASS"
J_RSLR="$WORK/rslr.jar"; login "$J_RSLR" "$RSLR_USER" "$RSLR_PASS"
J_SUBA="$WORK/suba.jar"; login "$J_SUBA" "$SUBA_USER" "$SUBA_PASS"
J_ADMN="$WORK/admn.jar"; login "$J_ADMN" "$ADMIN_USER" "$ADMIN_PASS"

code() {  # jar|-  method  path
    if [ "$1" = "-" ]; then curl -s -A "$UA" -X "$2" -o /dev/null -w '%{http_code}' "$BASE/$3"
    else curl -s -A "$UA" -b "$1" -X "$2" -o /dev/null -w '%{http_code}' "$BASE/$3"; fi
}

# --- status matrix (informational) -----------------------------------------
row() {
    printf '  %-38s ' "$1"
    for j in "-" "$J_CUST" "$J_RSLR" "$J_SUBA" "$J_ADMN"; do printf '%-6s' "$(code "$j" "$2" "$3")"; done
    printf '\n'
}
echo
echo "STATUS MATRIX  (200=render, 30x=bounce)"
printf '  %-38s %-6s%-6s%-6s%-6s%-6s\n' "endpoint" "anon" "cust0" "rslr1" "suba2" "sadm-1"
echo "  ------------------------------------------------------------------------"
row "pending"                 GET  "crypto_gateway/pending"
row "pending_clearsearch"     GET  "crypto_gateway/pending_clearsearchfilter"
row "cryptopay (topup)"       GET  "crypto_gateway/cryptopay"
row "payments"                GET  "crypto_gateway/payments"
row "payments_clearsearch"    GET  "crypto_gateway/payments_clearsearchfilter"
row "cryptosettings (SECRETS)" GET "crypto_gateway/cryptosettings/index"

# --- assertions ------------------------------------------------------------
# wc_ jar method path expected label   -- assert an exact status code
wc_() {
    local got; got="$(code "$1" "$2" "$3")"
    if [ "$got" = "$4" ]; then pass "$5" "HTTP $got"; else fail "$5" "want $4 got $got"; fi
}
# wn_ jar method path label             -- assert anything but 200 (a bounce)
wn_() {
    local got; got="$(code "$1" "$2" "$3")"
    if [ "$got" != "200" ]; then pass "$4" "bounced ($got)"; else fail "$4" "rendered 200 -- must not"; fi
}

echo
echo "1. customer surface: only customer(0)/provider get in; the guard is the method's own"
wc_ "$J_CUST" GET "crypto_gateway/pending"  200 "customer reaches pending"
wc_ "$J_CUST" GET "crypto_gateway/cryptopay" 200 "customer reaches topup"
wn_ "-"       GET "crypto_gateway/pending"      "anon cannot reach pending"
wn_ "$J_RSLR" GET "crypto_gateway/pending"      "reseller cannot reach pending"
wn_ "$J_SUBA" GET "crypto_gateway/cryptopay"    "sub-admin cannot reach topup"
wn_ "$J_ADMN" GET "crypto_gateway/pending"      "super-admin cannot reach pending (customer-only)"

echo
echo "2. F1 regression: the SECRETS page is super-admin ONLY (reseller must NOT get in)"
wc_ "$J_ADMN" GET "crypto_gateway/cryptosettings/index" 200 "super-admin reaches cryptosettings"
wn_ "$J_RSLR" GET "crypto_gateway/cryptosettings/index"     "RESELLER cannot reach cryptosettings"
wn_ "$J_SUBA" GET "crypto_gateway/cryptosettings/index"     "sub-admin cannot reach cryptosettings"
wn_ "$J_CUST" GET "crypto_gateway/cryptosettings/index"     "customer cannot reach cryptosettings"
wn_ "-"       GET "crypto_gateway/cryptosettings/index"     "anon cannot reach cryptosettings"

echo
echo "3. admin grid is super-admin ONLY"
wc_ "$J_ADMN" GET "crypto_gateway/payments" 200 "super-admin reaches payments"
wn_ "$J_RSLR" GET "crypto_gateway/payments"     "reseller cannot reach payments"
wn_ "$J_SUBA" GET "crypto_gateway/payments"     "sub-admin cannot reach payments"
wn_ "$J_CUST" GET "crypto_gateway/payments"     "customer cannot reach payments"

echo
echo "4. F3 regression: the search/clearsearch methods carry their own role guard"
wc_ "$J_CUST" GET "crypto_gateway/pending_clearsearchfilter"  200 "customer reaches pending_clearsearch"
wn_ "$J_RSLR" GET "crypto_gateway/pending_clearsearchfilter"      "reseller cannot reach pending_clearsearch"
wn_ "$J_SUBA" GET "crypto_gateway/pending_clearsearchfilter"      "sub-admin cannot reach pending_clearsearch"
wc_ "$J_ADMN" GET "crypto_gateway/payments_clearsearchfilter" 200 "super-admin reaches payments_clearsearch"
wn_ "$J_CUST" GET "crypto_gateway/payments_clearsearchfilter"     "customer cannot reach payments_clearsearch"
wn_ "$J_RSLR" GET "crypto_gateway/payments_clearsearchfilter"     "reseller cannot reach payments_clearsearch"

# ---------------------------------------------------------------------------
# A. harness inert over HTTP
# ---------------------------------------------------------------------------
echo
echo "A. cryptoharness is inert over HTTP"
PW_BEFORE="$(sq "SELECT password FROM accounts WHERE id=$ADMIN_ID")"
BAL_BEFORE="$(sq "SELECT balance FROM accounts WHERE id=$CUST_ID")"
for jar in "-" "$J_CUST"; do
    code "$jar" GET "crypto_gateway/cryptoharness/setpassword/$ADMIN_ID/pwned"  >/dev/null
    code "$jar" GET "crypto_gateway/cryptoharness/setbalance/$CUST_ID/99999999" >/dev/null
    code "$jar" GET "crypto_gateway/cryptoharness/credit/$CUST_ID/500/revhack"  >/dev/null
done
[ "$PW_BEFORE"  = "$(sq "SELECT password FROM accounts WHERE id=$ADMIN_ID")" ] \
    && pass "admin password unchanged by HTTP setpassword" \
    || fail "admin password CHANGED via HTTP" "harness executed over HTTP!"
[ "$BAL_BEFORE" = "$(sq "SELECT balance FROM accounts WHERE id=$CUST_ID")" ] \
    && pass "customer balance unchanged by HTTP setbalance/credit" \
    || fail "customer balance CHANGED via HTTP" "harness executed over HTTP!"
[ "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='revhack'")" = "0" ] \
    && pass "no ledger row created by HTTP credit" \
    || fail "HTTP credit created a ledger row"

# ---------------------------------------------------------------------------
# B. reconcile requires the installer secret over HTTP
# ---------------------------------------------------------------------------
echo
echo "B. cryptoreconcile/run shared-secret gate"
SECRET="$(sq "SELECT value FROM \`system\` WHERE name='crypto_reconcile_secret'")"
if [ -n "$SECRET" ]; then pass "installer generated crypto_reconcile_secret" "${#SECRET} chars"
else fail "crypto_reconcile_secret is EMPTY" "installer did not generate it (stale DB? re-run with --reset)"; fi

CRON_URL="$(sq "SELECT file_path FROM cron_settings WHERE name='Crypto Reconcile'")"
case "$CRON_URL" in
    *"cryptoreconcile/run/$SECRET/"*) pass "cron URL carries the secret" ;;
    *) fail "cron URL does not carry the secret" "$CRON_URL" ;;
esac

runbody() { curl -s -A "$UA" "$BASE/crypto_gateway/cryptoreconcile/run${1:+/$1}"; }
NO_SECRET="$(runbody '')"
WRONG="$(runbody "$(printf '%064d' 0)")"
RIGHT="$(runbody "$SECRET")"
printf '%s' "$NO_SECRET" | grep -q "busy=" && fail "anon WITHOUT secret triggered a sweep" "[$NO_SECRET]" \
                                           || pass "anon without secret is refused"
printf '%s' "$WRONG"     | grep -q "busy=" && fail "anon WRONG secret triggered a sweep" \
                                           || pass "anon with wrong secret is refused"
printf '%s' "$RIGHT"     | grep -q "busy=" && pass "correct secret runs the sweep" "[$(printf '%s' "$RIGHT" | tr -d '\n')]" \
                                           || fail "correct secret did NOT run" "[$RIGHT]"

# ---------------------------------------------------------------------------
# C. IDOR
# ---------------------------------------------------------------------------
echo
echo "C. IDOR -- 9001 vs 9002's pending top-up"
sq "DELETE FROM crypto_payment WHERE order_ref LIKE 'rev-idor-%'"
sq "INSERT INTO crypto_payment
      (accountid, reseller_id, processor, processor_ref, order_ref, redirect_url,
       requested_amount, quoted_amount, quote_currency, base_currency,
       account_currency, status, created_at, updated_at)
    VALUES
      ($CUS2_ID, 0, 'stub', 'revidorref0000000000000000000001', 'rev-idor-9002',
       'http://victim.example/checkout/9002',
       '25.00','25.00','EUR','USD','USD','OPEN', NOW(), NOW())"
RLOC="$(curl -s -A "$UA" -b "$J_CUST" -o /dev/null -w '%{redirect_url}' \
    "$BASE/crypto_gateway/pending_resume/rev-idor-9002")"
case "$RLOC" in
    *victim.example*) fail "9001 resumed 9002's checkout (IDOR)" "$RLOC";;
    *)                pass "9001 cannot resume 9002's checkout";;
esac
code "$J_CUST" GET "crypto_gateway/pending_cancel/rev-idor-9002" >/dev/null
[ "$(sq "SELECT status FROM crypto_payment WHERE order_ref='rev-idor-9002'")" = "OPEN" ] \
    && pass "9001 cannot cancel 9002's top-up" \
    || fail "9001 CANCELLED 9002's top-up (IDOR)"
code "$J_CUS2" GET "crypto_gateway/pending_cancel/rev-idor-9002" >/dev/null
[ "$(sq "SELECT status FROM crypto_payment WHERE order_ref='rev-idor-9002'")" = "CANCELLED" ] \
    && pass "9002 can cancel its own top-up (probe is not vacuous)" \
    || fail "owner cancel did not work" "test vacuous"

# ---------------------------------------------------------------------------
# Canary
# ---------------------------------------------------------------------------
if [ "${CRYPTO_GATEWAY_CANARY:-}" = "1" ]; then
    fail "CANARY" "canary armed -- this failure is expected and required"
fi

echo
echo "=============================================================="
if [ "$FAIL" -eq 0 ]; then echo " slice 11 PASS -- access-control invariants hold"; exit 0; fi
echo " slice 11 FAIL -- $FAIL invariant(s) failed"; exit 1
