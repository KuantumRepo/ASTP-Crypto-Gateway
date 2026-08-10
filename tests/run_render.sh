#!/usr/bin/env bash
#
# Crypto Gateway -- slice 10: routes resolve, and pages actually render.
#
# Runs INSIDE the php container. The slice suite until now exercised controller
# CLASSES directly -- it never asked the router to resolve an installed URL, and
# it never rendered a page through a real HTTP request with a real session. A
# settings view that extends the wrong master template, or a menu row pointing
# at a mis-cased controller file, passes every class-level test and still shows
# a broken page (or a 404) the moment someone clicks it. Those are exactly the
# two failures reported from the first live install.
#
# Two parts:
#
#   Part 1 (route_resolve_probe.php): every menu_modules and cron_settings URL
#   the installer writes resolves, the MX_Router way, to a controller FILE that
#   exists at the exact case used and a public method on it.
#
#   Part 2 (this script): each page is fetched over HTTP with a logged-in
#   session and asserted to return the RIGHT status for the role AND, when it is
#   a 200, to contain the content that page is supposed to render -- paired with
#   a marker that MUST be absent, so a blank or error page cannot pass. In
#   particular the settings page must render its processor selector and must NOT
#   carry the systems/configuration sidebar it used to graft itself onto, and
#   the admin-only settings page must bounce a customer.
#
# Usage: ./run_render.sh <app-root>
#
set -u

APP="${1:-/var/www/html/astpp}"
[ -f "$APP/index.php" ] || { echo "error: $APP/index.php not found" >&2; exit 64; }

HERE="$(cd "$(dirname "$0")" && pwd)"
ADDON_ROOT="$(cd "$HERE/.." && pwd)"
INSTALL_SQL="$ADDON_ROOT/database/crypto_gateway_1.0.0.sql"
MODULES_DIR="$APP/application/modules"
CONF="/var/lib/astpp/astpp-config.conf"

PORT=8151
HOST=127.0.0.1
BASE="http://$HOST:$PORT/index.php"
UA="crypto-render-test/1.0"

ADMIN_ID=1
ADMIN_USER="admin"
ADMIN_PASS='Render#Admin9x'
CUST_ID=9001
CUST_USER="CRYPTOTEST1"
CUST_PASS='Render#Cust9x'

WORK="$(mktemp -d)"
SRVLOG="$WORK/server.log"
JAR_ADMIN="$WORK/admin.jar"
JAR_CUST="$WORK/cust.jar"

FAILURES=0
pass() { printf '  ok    %-52s %s\n' "$1" "${2:-}"; }
fail() { printf '  FAIL  %-52s %s\n' "$1" "${2:-}"; FAILURES=$((FAILURES+1)); }

sq() { mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }

# encode() as ASTPP stores it: BF-ECB has a zero-length IV, so the cipher is
# deterministic, and the key is read from the SAME conf the running app reads,
# so the value we write matches what verify_login() will compute from the
# submitted password. (common.php:2065, auth_model.php:27-30.)
enc() {
    php -r '
        $cfg = parse_ini_file($argv[2]);
        $c = openssl_encrypt($argv[1], "BF-ECB", $cfg["PRIVATE_KEY"], OPENSSL_RAW_DATA, false);
        echo str_replace(["+","/","="], ["-","\$",""], base64_encode($c));
    ' "$1" "$CONF"
}

# Snapshot the two passwords we are about to overwrite, and put them back on the
# way out so this test does not mutate the shared fixture for other slices.
ADMIN_PW_ORIG="$(sq "SELECT password FROM accounts WHERE id=$ADMIN_ID")"
CUST_PW_ORIG="$(sq "SELECT password FROM accounts WHERE id=$CUST_ID")"

cleanup() {
    [ -n "${SRV_PID:-}" ] && kill "$SRV_PID" 2>/dev/null
    [ -n "$ADMIN_PW_ORIG" ] && sq "UPDATE accounts SET password='$(printf '%s' "$ADMIN_PW_ORIG" | sed "s/'/''/g")' WHERE id=$ADMIN_ID"
    [ -n "$CUST_PW_ORIG" ]  && sq "UPDATE accounts SET password='$(printf '%s' "$CUST_PW_ORIG" | sed "s/'/''/g")'  WHERE id=$CUST_ID"
    rm -rf "$WORK"
}
trap cleanup EXIT

echo "=============================================================="
echo " slice 10 | routes resolve + pages render"
echo " app=$APP"
echo "=============================================================="

# ---------------------------------------------------------------------------
# Part 1 -- route resolution
# ---------------------------------------------------------------------------
echo
echo "Part 1. installed routes resolve to controller+method"
if php "$HERE/route_resolve_probe.php" "$INSTALL_SQL" "$MODULES_DIR"; then
    pass "route_resolve_probe" "all installed routes resolved"
else
    fail "route_resolve_probe" "one or more installed routes did not resolve"
fi

# ---------------------------------------------------------------------------
# Part 1b -- grid views initialise inside $(document).ready
#
# The <script> that calls build_grid() is emitted in the <head>, but the grid
# <table> lives in the content block (the <body>) and does not exist yet when
# the head is parsed. A RAW build_grid() call there attaches to nothing, fires
# no data request, and the grid renders blank -- which is exactly how the
# customer's Crypto Pending page showed up empty on the live server. Core ASTPP
# grid views all wrap the call in $(document).ready. The HTTP render checks
# below cannot catch this (they do not run JS), so assert it statically: every
# build_grid( in a crypto grid view must be indented (inside a ready handler),
# never at column 0.
# ---------------------------------------------------------------------------
echo
echo "Part 1b. grid views call build_grid inside document.ready (not raw in <head>)"
VIEWS_DIR="$APP/application/modules/crypto_gateway/views"
for gv in view_crypto_pending.php view_crypto_payments.php; do
    f="$VIEWS_DIR/$gv"
    if ! grep -q 'build_grid(' "$f"; then
        fail "$gv build_grid" "no build_grid call found"
        continue
    fi
    # A raw top-level call sits at column 0; a wrapped one is indented.
    if grep -qE '^build_grid\(' "$f"; then
        fail "$gv build_grid" "called RAW at top level -- grid will be blank; wrap in \$(document).ready"
    else
        pass "$gv build_grid" "wrapped (indented), not raw at <head> top level"
    fi
done

# ---------------------------------------------------------------------------
# Part 2 -- render matrix
# ---------------------------------------------------------------------------
echo
echo "Part 2. pages render over HTTP with a real session"

# Give both accounts a known password.
sq "UPDATE accounts SET password='$(enc "$ADMIN_PASS")' WHERE id=$ADMIN_ID"
sq "UPDATE accounts SET password='$(enc "$CUST_PASS")'  WHERE id=$CUST_ID"

# The settings page needs a processor selected and a secret set so its health
# panel and selector render the way an operator sees them.
sq "UPDATE \`system\` SET value='stub' WHERE name='crypto_processor'"
sq "UPDATE \`system\` SET value='render-secret' WHERE name='crypto_webhook_secret'"

# Server. CRYPTO_GATEWAY_HARNESS keeps adapters off the network; the render path
# does not depend on it, but it keeps the environment identical to the rest of
# the suite.
CRYPTO_GATEWAY_HARNESS=1 php -S "$HOST:$PORT" -t "$APP" > "$SRVLOG" 2>&1 &
SRV_PID=$!

for i in $(seq 1 50); do
    curl -sS -o /dev/null "$BASE/login/login" 2>/dev/null && break
    sleep 0.2
    [ "$i" = "50" ] && { echo "error: server did not start" >&2; cat "$SRVLOG" >&2; exit 1; }
done

# --- login helpers -------------------------------------------------------

# login <jar> <user> <pass> <label>: success is a redirect (302); a re-rendered
# login form (200) means the credentials were rejected.
login() {
    local jar="$1" user="$2" pass="$3" label="$4"
    local code
    code=$(curl -s -A "$UA" -c "$jar" -o "$WORK/login_$label.html" -w '%{http_code}' \
        --data-urlencode "username=$user" --data-urlencode "password=$pass" \
        "$BASE/login/login")
    case "$code" in
        30*) pass "login $label" "authenticated (HTTP $code)";;
        *)   fail "login $label" "expected redirect, got HTTP $code";;
    esac
}

# get <jar> <path> -> writes body to $WORK/resp.html, echoes status code
GET() {
    curl -s -A "$UA" -b "$1" -o "$WORK/resp.html" -w '%{http_code}' "$BASE/$2"
}

ERR_MARKERS='A PHP Error was encountered|A Database Error Occurred|Fatal error|Parse error|Call to undefined|Unable to locate|Severity: (Error|Warning)'

# assert_200_contains <jar> <path> <label> <must-contain> <must-not-contain>
assert_200_contains() {
    local jar="$1" path="$2" label="$3" want="$4" notwant="$5"
    local code; code=$(GET "$jar" "$path")
    local body="$WORK/resp.html"
    if [ "$code" != "200" ]; then
        fail "$label status" "expected 200, got $code"
        return
    fi
    pass "$label status" "HTTP 200"
    if grep -qiE "$ERR_MARKERS" "$body"; then
        fail "$label clean"  "page carries an error/warning marker"
    else
        pass "$label clean"  "no error markers"
    fi
    if grep -qF "$want" "$body"; then
        pass "$label content" "contains '$want'"
    else
        fail "$label content" "missing '$want'"
    fi
    if [ -n "$notwant" ]; then
        if grep -qF "$notwant" "$body"; then
            fail "$label guard" "unexpectedly contains '$notwant'"
        else
            pass "$label guard" "absent '$notwant'"
        fi
    fi
}

# assert_bounced <jar> <path> <label>: role is not allowed here, so the page
# must redirect (3xx), never render 200, and never 500/error.
assert_bounced() {
    local jar="$1" path="$2" label="$3"
    local code; code=$(GET "$jar" "$path")
    case "$code" in
        200) fail "$label bounced" "rendered 200 for a role that must not see it";;
        30*) pass "$label bounced" "redirected (HTTP $code)";;
        5*)  fail "$label bounced" "server error (HTTP $code)";;
        *)   fail "$label bounced" "unexpected HTTP $code";;
    esac
}

echo
echo "  -- sessions --"
login "$JAR_ADMIN" "$ADMIN_USER" "$ADMIN_PASS" "admin"
login "$JAR_CUST"  "$CUST_USER"  "$CUST_PASS"  "customer"

echo
echo "  -- admin sees admin pages --"
# The regression that started this slice: the settings page must render its
# processor selector and must NOT carry the systems-config settings sidebar it
# used to graft itself onto. That sidebar is emitted only by
# left_panel_setting_master as <ul class='sidemenu'> -- the marker to guard on.
# (A plain 'systems/configuration/' link is NOT a valid marker: the standard
# admin nav carries one on every admin page, correct pages included.)
assert_200_contains "$JAR_ADMIN" "crypto_gateway/cryptosettings/index" \
    "settings(admin)" 'name="crypto_processor"' "class='sidemenu'"
assert_200_contains "$JAR_ADMIN" "crypto_gateway/payments" \
    "payments(admin)" 'crypto_payments_grid' 'crypto_pending_grid'

echo
echo "  -- customer sees customer pages --"
assert_200_contains "$JAR_CUST" "crypto_gateway/pending" \
    "pending(customer)" 'crypto_pending_grid' 'crypto_payments_grid'
assert_200_contains "$JAR_CUST" "crypto_gateway/cryptopay" \
    "topup(customer)" 'crypto_gateway/cryptopay/create' ''

echo
echo "  -- role boundaries hold both ways --"
# Customer-facing pages bounce an admin (customer-only by design).
assert_bounced "$JAR_ADMIN" "crypto_gateway/pending"  "pending(admin)"
assert_bounced "$JAR_ADMIN" "crypto_gateway/cryptopay" "topup(admin)"
# Admin pages -- including the secrets page whose new astpp/form ACL closes the
# hole where any logged-in customer could read/rotate processor secrets -- bounce
# a customer.
assert_bounced "$JAR_CUST" "crypto_gateway/cryptosettings/index" "settings(customer)"
assert_bounced "$JAR_CUST" "crypto_gateway/payments"             "payments(customer)"

# ---------------------------------------------------------------------------
# Canary
# ---------------------------------------------------------------------------
if [ "${CRYPTO_GATEWAY_CANARY:-}" = "1" ]; then
    fail "CANARY" "canary armed -- this failure is expected and required"
fi

echo
echo "=============================================================="
if [ "$FAILURES" -eq 0 ]; then
    echo " slice 10 PASS -- routes resolve and every page renders for its role"
    exit 0
fi
echo " slice 10 FAIL -- $FAILURES check(s) failed"
exit 1
