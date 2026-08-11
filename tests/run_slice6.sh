#!/usr/bin/env bash
#
# Crypto Gateway -- slice 6: surfaces, and the whole customer journey.
#
# Runs INSIDE the php container. Real HTTP, a real login session, the actual
# sequence a customer walks: log in, open the top-up, abandon it, resume it,
# get credited by webhook, see it in history.
#
#   A. Menu/permission SQL: labels unique in every userlevel that sees them,
#      never 'Configuration', never empty. permission.php:59 drops silently.
#   B. Admin settings land on the payment_methods tab; secrets stay off it.
#   C. The customer journey, start to finish.
#   D. Abandoned-checkout resume, and the pending cap with cancel.
#   E. History: the credited top-up reaches user/user_refill_report.
#   F. Review queue: second-settlement and EXPIRED rows are visible, and
#      mark-reviewed clears them.
#
# Usage: ./run_slice6.sh <app-root>
#
set -u

APP="${1:-/var/www/html/astpp}"
[ -f "$APP/index.php" ] || { echo "error: $APP/index.php not found" >&2; exit 64; }

HERE="$(cd "$(dirname "$0")" && pwd)"
PORT=8156
HOST=127.0.0.1
BASE="http://$HOST:$PORT/index.php"

ACCOUNT=9001
SECRET='slice6-secret'
PASSWORD='Crypt0-Test-Pw9'
WORK="$(mktemp -d)"
STUB="$WORK/stub.json"
JAR="$WORK/cookies.txt"

FAILURES=0
check() {
    if [ "$2" = "$3" ]; then printf '  ok    %-52s %s\n' "$1" "$2"
    else printf '  FAIL  %-52s got=%s want=%s\n' "$1" "$2" "$3"; FAILURES=$((FAILURES+1)); fi
}

sq() { mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }
ci() { ( cd "$APP" && CRYPTO_GATEWAY_HARNESS=1 php index.php "$1" ) 2>&1; }

cleanup() { [ -n "${SRV_PID:-}" ] && kill "$SRV_PID" 2>/dev/null; rm -rf "$WORK"; }
trap cleanup EXIT

echo "=============================================================="
echo " slice 6 | surfaces + customer journey"
echo "=============================================================="

# ---------------------------------------------------------------------------
echo
echo "A. menu labels survive permission.php's silent dedup"

# permission.php:59 keys the visible menu on menu_label ALONE, globally, and
# drops duplicates with no diagnostic. Our four labels must each be unique
# within every userlevel that can see them, and none may be 'Configuration'
# or empty -- both are dropped unconditionally.
for lbl in "Crypto TopUp:0" "Crypto Pending:0" "Crypto Payments:-1" "Crypto Gateway:-1"; do
    label="${lbl%:*}"; ulevel="${lbl##*:}"
    # How many menu_modules rows carry this label AND are in this userlevel's list?
    cnt=$(sq "SELECT COUNT(*) FROM menu_modules m
              JOIN userlevels u ON FIND_IN_SET(m.id, u.module_permissions)
              WHERE u.userlevelid = $ulevel AND m.menu_label = '$label'")
    check "label '$label' unique in userlevel $ulevel" "$cnt" "1"
done
check "no label is 'Configuration'" \
    "$(sq "SELECT COUNT(*) FROM menu_modules WHERE module_name='crypto_gateway' AND menu_label='Configuration'")" "0"
check "no label is empty" \
    "$(sq "SELECT COUNT(*) FROM menu_modules WHERE module_name='crypto_gateway' AND menu_label=''")" "0"
# Paired positive: the rows actually exist and are wired to their userlevels,
# so the uniqueness above is 'exactly one', not 'none'.
check "customer sees TopUp + Pending (2 rows)" \
    "$(sq "SELECT COUNT(*) FROM menu_modules m JOIN userlevels u ON FIND_IN_SET(m.id,u.module_permissions)
           WHERE u.userlevelid=0 AND m.module_name='crypto_gateway'")" "2"
check "admin sees Payments + Gateway (2 rows)" \
    "$(sq "SELECT COUNT(*) FROM menu_modules m JOIN userlevels u ON FIND_IN_SET(m.id,u.module_permissions)
           WHERE u.userlevelid=-1 AND m.module_name='crypto_gateway'")" "2"

# ---------------------------------------------------------------------------
echo
echo "B. admin settings placement"

# 10 as of 1.0.1: crypto_fee_paid_by_user joined the tab.
check "non-secret rows on the payment_methods tab" \
    "$(sq "SELECT COUNT(*) FROM \`system\` WHERE group_title='payment_methods' AND name LIKE 'crypto_%' AND is_display=0")" "10"
check "secret rows are NOT on it" \
    "$(sq "SELECT COUNT(*) FROM \`system\` WHERE group_title='payment_methods' AND name IN ('crypto_webhook_secret','crypto_paymento_api_key','crypto_nowpayments_api_key')")" "0"
check "secrets are hidden (is_display=1)" \
    "$(sq "SELECT COUNT(*) FROM \`system\` WHERE name IN ('crypto_webhook_secret','crypto_paymento_api_key','crypto_nowpayments_api_key') AND is_display=1")" "3"

# ---------------------------------------------------------------------------
echo
echo "C. the customer journey, start to finish"

# Configure the gateway for the stub, prepaid customer, known password.
sq "UPDATE \`system\` SET value='stub'    WHERE name='crypto_processor'"
sq "UPDATE \`system\` SET value='$SECRET' WHERE name='crypto_webhook_secret'"
sq "UPDATE \`system\` SET value='2.5'     WHERE name='crypto_markup_percent'"
sq "UPDATE accounts SET balance=100.00000, posttoexternal=0, status=0, deleted=0 WHERE id=$ACCOUNT"
sq "DELETE FROM crypto_payment WHERE accountid=$ACCOUNT AND order_ref LIKE 'cg%'"
: > "$STUB"
ci "crypto_gateway/cryptoharness/setpassword/$ACCOUNT/$PASSWORD" >/dev/null

ACC_NUM=$(sq "SELECT number FROM accounts WHERE id=$ACCOUNT")

CRYPTO_GATEWAY_HARNESS=1 CRYPTO_GATEWAY_STUB_SCRIPT="$STUB" \
    php -S "$HOST:$PORT" -t "$APP" > "$WORK/server.log" 2>&1 &
SRV_PID=$!
for i in $(seq 1 50); do curl -sS -o /dev/null "$BASE/crypto_gateway/cryptopay/" 2>/dev/null && break; sleep 0.2; done

# --- log in as the customer, exactly as a browser does --------------------
curl -sS -c "$JAR" -o /dev/null "$BASE/login/login" 2>/dev/null
LOGIN_CODE=$(curl -sS -b "$JAR" -c "$JAR" -o "$WORK/login.html" -w '%{http_code}' \
    --data "username=$ACC_NUM&password=$PASSWORD" "$BASE/login/login/" 2>/dev/null)
LOGGED_IN=$(sq "SELECT COUNT(*) FROM accounts WHERE id=$ACCOUNT")  # sanity
# Session established if we can now load a customer-only page without redirect.
TOPUP_CODE=$(curl -sS -b "$JAR" -c "$JAR" -o "$WORK/topup.html" -w '%{http_code}' "$BASE/crypto_gateway/cryptopay/" 2>/dev/null)
check "customer reached the top-up page" "$TOPUP_CODE" "200"
check "  and it is the top-up form, not a login redirect" \
    "$(grep -qi 'Amount to add' "$WORK/topup.html" && echo yes || echo no)" "yes"

# --- click "top up": POST an amount --------------------------------------
BEFORE_ROWS=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")
curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code}' \
    --data "amount=40.00" "$BASE/crypto_gateway/cryptopay/create" >/dev/null 2>&1
OPEN_NOW=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")
check "top-up created one OPEN row"      "$((OPEN_NOW - BEFORE_ROWS))" "1"

OREF=$(sq "SELECT order_ref FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN' ORDER BY id DESC LIMIT 1")
REF=$(sq "SELECT processor_ref FROM crypto_payment WHERE order_ref='$OREF'")
check "redirect url stored for resume"   "$(sq "SELECT redirect_url IS NOT NULL AND redirect_url<>'' FROM crypto_payment WHERE order_ref='$OREF'")" "1"
check "quote applied the 2.5% markup"    "$(sq "SELECT markup_amount FROM crypto_payment WHERE order_ref='$OREF'")" "1.00000"

# --- abandon: the customer closes the tab (we simply do nothing) ----------
# --- resume: come back, see the pending row, resume it --------------------
PEND_CODE=$(curl -sS -b "$JAR" -c "$JAR" -o "$WORK/pending.html" -w '%{http_code}' "$BASE/crypto_gateway/pending/" 2>/dev/null)
check "pending page loads"               "$PEND_CODE" "200"
# The JSON feed is what the grid renders; assert the row and its Resume action.
curl -sS -b "$JAR" -c "$JAR" -o "$WORK/pending.json" "$BASE/crypto_gateway/pending_json?rp=20&page=1&sortname=&sortorder=" 2>/dev/null
check "pending row visible in the feed"  "$(grep -c "$OREF" "$WORK/pending.json")" "1"
check "  with a Resume action"           "$(grep -c 'Resume' "$WORK/pending.json")" "1"
RESUME_LOC=$(curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{redirect_url}' "$BASE/crypto_gateway/pending_resume/$OREF" 2>/dev/null)
check "resume redirects to the stored processor url" \
    "$([ -n "$RESUME_LOC" ] && echo yes || echo no)" "yes"

# --- pay: the processor confirms; the webhook credits ---------------------
printf '{"%s":{"kind":"confirmed","fiat":"40.00","currency":"EUR","expected":"0.0016","received":"0.0016"}}\n' \
    "$REF" > "$STUB"
BODY="{\"ref\":\"$REF\",\"status\":\"Paid\"}"
SIG="$(php -r 'echo strtoupper(hash_hmac("sha256",$argv[1],$argv[2]));' "$BODY" "$SECRET")"
curl -sS -o /dev/null --max-time 20 -X POST "$BASE/crypto_gateway/cryptowebhook/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $SIG" --data-binary "$BODY"

check "balance credited by the requested amount" \
    "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "140.00000"
check "the pending row is now CREDITED"  "$(sq "SELECT status FROM crypto_payment WHERE order_ref='$OREF'")" "CREDITED"

# --- history: it shows up in the customer refill report -------------------
check "credit reaches user_refill_report (product_category=3)" \
    "$(sq "SELECT COUNT(*) FROM payment_transaction pt JOIN invoice_details i ON pt.id=i.payment_id
           WHERE pt.accountid=$ACCOUNT AND i.product_category=3 AND pt.transaction_id='$REF'")" "1"
check "  and it is a REFILL charge (admin refill report + PDF)" \
    "$(sq "SELECT COUNT(*) FROM invoice_details i JOIN payment_transaction pt ON pt.id=i.payment_id
           WHERE pt.transaction_id='$REF' AND i.charge_type='REFILL' AND i.is_tax=0")" "1"

# ---------------------------------------------------------------------------
echo
echo "D. pending cap and cancel"

sq "UPDATE accounts SET balance=100.00000 WHERE id=$ACCOUNT"
sq "DELETE FROM crypto_payment WHERE accountid=$ACCOUNT AND order_ref LIKE 'cg%'"
: > "$STUB"
for n in 1 2 3; do
    curl -sS -b "$JAR" -c "$JAR" -o /dev/null --data "amount=1$n.00" "$BASE/crypto_gateway/cryptopay/create" >/dev/null 2>&1
done
check "three top-ups open"               "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")" "3"
# The fourth is refused, not created.
curl -sS -b "$JAR" -c "$JAR" -o /dev/null --data "amount=14.00" "$BASE/crypto_gateway/cryptopay/create" >/dev/null 2>&1
check "the fourth is refused by the cap" "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")" "3"

# Cancel one: releases its collision key, frees a slot.
CANCEL_REF=$(sq "SELECT order_ref FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN' ORDER BY id ASC LIMIT 1")
curl -sS -b "$JAR" -c "$JAR" -o /dev/null "$BASE/crypto_gateway/pending_cancel/$CANCEL_REF" 2>/dev/null
check "cancelled row is CANCELLED"       "$(sq "SELECT status FROM crypto_payment WHERE order_ref='$CANCEL_REF'")" "CANCELLED"
check "  collision key released"         "$(sq "SELECT collision_key IS NULL FROM crypto_payment WHERE order_ref='$CANCEL_REF'")" "1"
check "  a slot is now free"             "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")" "2"
# And a new one can be created again -- paired positive that cancel really freed it.
curl -sS -b "$JAR" -c "$JAR" -o /dev/null --data "amount=15.00" "$BASE/crypto_gateway/cryptopay/create" >/dev/null 2>&1
check "  fourth now accepted after cancel" "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")" "3"

# A cross-account cancel must do nothing: the WHERE binds accountid.
OTHER_REF=$(sq "SELECT order_ref FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN' ORDER BY id DESC LIMIT 1")
sq "UPDATE crypto_payment SET accountid=9002 WHERE order_ref='$OTHER_REF'"
curl -sS -b "$JAR" -c "$JAR" -o /dev/null "$BASE/crypto_gateway/pending_cancel/$OTHER_REF" 2>/dev/null
check "cannot cancel another account's row" "$(sq "SELECT status FROM crypto_payment WHERE order_ref='$OTHER_REF'")" "OPEN"
sq "DELETE FROM crypto_payment WHERE accountid IN ($ACCOUNT,9002) AND order_ref LIKE 'cg%'"

# ---------------------------------------------------------------------------
echo
echo "F. review queue: genuine flags surface and notify; routine ones do not"

sq "DELETE FROM crypto_payment WHERE order_ref LIKE 'cg-rev%'"
sq "DELETE FROM mail_details WHERE template='crypto_review_alert'" 2>/dev/null
sq "UPDATE invoice_conf SET emailaddress='ops@example.invalid' WHERE accountid=1"
sq "UPDATE \`system\` SET value='1' WHERE name='crypto_review_notify'"

seed_flag() { # order_ref status reason needs_review
    sq "INSERT INTO crypto_payment (accountid,reseller_id,processor,processor_ref,order_ref,
          requested_amount,quoted_amount,quote_currency,base_currency,account_currency,
          status,review_reason,needs_review,created_at,updated_at)
        VALUES ($ACCOUNT,0,'nowpayments','ref-$1','$1',25,25,'EUR','USD','USD',
                '$2','$3',$4,NOW(),NOW())"
}
seed_flag cg-rev-ss    CREDITED      'second_settlement:pay2'                         1
seed_flag cg-rev-close CLOSED_UNPAID 'terminal_without_creditable_settlement: FAILED' 1
seed_flag cg-rev-exp   EXPIRED       'quote_expired'                                  0
seed_flag cg-rev-can   CANCELLED     'cancelled_by_customer'                          0

check "genuine review items flagged needs_review" \
    "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE order_ref LIKE 'cg-rev%' AND needs_review=1")" "2"
check "routine bookkeeping is NOT flagged" \
    "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE order_ref LIKE 'cg-rev%' AND needs_review=0")" "2"
check "quote_expired stays out of the review queue" \
    "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE order_ref='cg-rev-exp' AND needs_review=1")" "0"

MAILS_BEFORE=$(sq "SELECT COUNT(*) FROM mail_details WHERE template='crypto_review_alert'")
ci "crypto_gateway/cryptoreconcile/run" >/dev/null 2>&1
MAILS_AFTER=$(sq "SELECT COUNT(*) FROM mail_details WHERE template='crypto_review_alert'")
check "one digest email queued"          "$((MAILS_AFTER - MAILS_BEFORE))" "1"
check "  addressed to the company email" \
    "$(sq "SELECT to_addr FROM (SELECT \`to\` AS to_addr, id FROM mail_details WHERE template='crypto_review_alert' ORDER BY id DESC LIMIT 1) x")" "ops@example.invalid"
check "  queued (status=1) for BroadcastEmail" \
    "$(sq "SELECT status FROM mail_details WHERE template='crypto_review_alert' ORDER BY id DESC LIMIT 1")" "1"
check "  body names both flagged refs" \
    "$(sq "SELECT body LIKE '%ref-cg-rev-ss%' AND body LIKE '%ref-cg-rev-close%' FROM mail_details WHERE template='crypto_review_alert' ORDER BY id DESC LIMIT 1")" "1"
check "  body omits the routine rows" \
    "$(sq "SELECT body LIKE '%quote_expired%' OR body LIKE '%cancelled_by_customer%' FROM mail_details WHERE template='crypto_review_alert' ORDER BY id DESC LIMIT 1")" "0"
check "  flagged rows watermarked as notified" \
    "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE order_ref LIKE 'cg-rev%' AND review_notified_at IS NOT NULL")" "2"

ci "crypto_gateway/cryptoreconcile/run" >/dev/null 2>&1
check "no duplicate email on the next sweep" \
    "$(sq "SELECT COUNT(*) FROM mail_details WHERE template='crypto_review_alert'")" "$MAILS_AFTER"

REV_ID=$(sq "SELECT id FROM crypto_payment WHERE order_ref='cg-rev-ss'")
sq "UPDATE crypto_payment SET reviewed_by='opadmin', reviewed_at=NOW() WHERE id=$REV_ID AND needs_review=1 AND reviewed_at IS NULL"
check "one genuine item still needs review" \
    "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE order_ref LIKE 'cg-rev%' AND needs_review=1 AND reviewed_at IS NULL")" "1"
check "  reviewed one records who + when" \
    "$(sq "SELECT reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL FROM crypto_payment WHERE id=$REV_ID")" "1"
check "  but keeps the reason" \
    "$(sq "SELECT review_reason FROM crypto_payment WHERE id=$REV_ID")" "second_settlement:pay2"

CUST_ADMIN=$(curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code}' "$BASE/crypto_gateway/payments/" 2>/dev/null)
check "customer redirected off the admin grid" \
    "$([ "$CUST_ADMIN" = "302" ] || [ "$CUST_ADMIN" = "303" ] && echo redirected || echo "$CUST_ADMIN")" "redirected"
check "  same controller serves the customer its own page" \
    "$(curl -sS -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code}' "$BASE/crypto_gateway/pending/" 2>/dev/null)" "200"

sq "DELETE FROM crypto_payment WHERE order_ref LIKE 'cg-rev%'"

# ---------------------------------------------------------------------------
echo
echo "G. an errored delivery is recorded as an exception, so it is countable"

sq "DELETE FROM crypto_webhook_event"
sq "DELETE FROM crypto_payment WHERE processor_ref='cg-exc-ref'"
sq "INSERT INTO crypto_payment (accountid,reseller_id,processor,processor_ref,order_ref,
      requested_amount,quoted_amount,quote_currency,base_currency,account_currency,
      status,created_at,updated_at)
    VALUES ($ACCOUNT,0,'stub','cg-exc-ref','cg-exc',25,25,'EUR','USD','USD','OPEN',NOW(),NOW())"
printf '{"cg-exc-ref":{"kind":"error"}}\n' > "$WORK/stub_exc.json"

EXCPORT=8157
CRYPTO_GATEWAY_HARNESS=1 CRYPTO_GATEWAY_STUB_SCRIPT="$WORK/stub_exc.json" \
    php -S "$HOST:$EXCPORT" -t "$APP" > "$WORK/exc_server.log" 2>&1 &
EXC_PID=$!
for i in $(seq 1 40); do curl -sS -o /dev/null "http://$HOST:$EXCPORT/index.php/crypto_gateway/cryptowebhook/x" 2>/dev/null && break; sleep 0.2; done

EBODY='{"ref":"cg-exc-ref","status":"Paid"}'
ESIG="$(php -r 'echo strtoupper(hash_hmac("sha256",$argv[1],$argv[2]));' "$EBODY" "$SECRET")"
ECODE=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 20 -X POST \
    "http://$HOST:$EXCPORT/index.php/crypto_gateway/cryptowebhook/paymento" \
    -H "Content-Type: application/json" -H "X-Stub-Signature: $ESIG" --data-binary "$EBODY")
kill $EXC_PID 2>/dev/null

check "errored delivery still answered 200"  "$ECODE" "200"
check "  recorded as an exception"           "$(sq "SELECT COUNT(*) FROM crypto_webhook_event WHERE outcome='exception'")" "1"
check "  nothing credited on the errored delivery" \
    "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='cg-exc-ref'")" "0"
sq "DELETE FROM crypto_payment WHERE processor_ref='cg-exc-ref'"
sq "DELETE FROM crypto_webhook_event"

# ---------------------------------------------------------------------------
echo
echo "H. settings reach behaviour, through the REAL save path"

# A live operator changed the minimum top-up in ASTPP's settings grid and the
# database never moved: the grid popup's save handler updates
# WHERE name = <numeric id>, matches nothing, and reports success. The add-on
# settings page is the save path that works, and this section holds it to
# that: every assertion here goes save-endpoint -> database -> CUSTOMER
# BEHAVIOUR. A row that changes but changes nothing would still fail here.

AJ="$WORK/admin.jar"
APW='Slice6-Adm1n-Pw'
PK=$(sed -n 's/^PRIVATE_KEY = "\(.*\)"/\1/p' /var/lib/astpp/astpp-config.conf)
AENC=$(php -r '
$iv = openssl_cipher_iv_length("BF-ECB");
$e = openssl_encrypt($argv[1], "BF-ECB", $argv[2], OPENSSL_RAW_DATA, $iv > 0 ? openssl_random_pseudo_bytes($iv) : "");
echo str_replace(array("+","/","="), array("-","\$",""), base64_encode($e));
' "$APW" "$PK")
sq "UPDATE accounts SET password='$AENC' WHERE id=1"
ANUM=$(sq "SELECT number FROM accounts WHERE id=1")
curl -sS -c "$AJ" -o /dev/null "$BASE/login/login" 2>/dev/null
curl -sS -b "$AJ" -c "$AJ" -o /dev/null --data "username=$ANUM&password=$APW" "$BASE/login/login/" 2>/dev/null
ACODE=$(curl -sS -b "$AJ" -o /dev/null -w '%{http_code}' "$BASE/crypto_gateway/cryptosettings/" 2>/dev/null)
check "admin reached the settings page" "$ACODE" "200"

# The stable part of every save POST: fields whose values this section keeps.
SAVE_BASE="crypto_processor=stub&crypto_markup_percent=2.5&crypto_quote_lifetime=2880&crypto_reconcile_batch=25&crypto_fee_paid_by_user=1&crypto_review_notify=1"
save_loc() { curl -sS -b "$AJ" -o /dev/null -w '%{redirect_url}' --data "$SAVE_BASE&$1" "$BASE/crypto_gateway/cryptosettings/save" 2>/dev/null; }

sq "DELETE FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'"

# 1. A valid save lands in the database...
LOC=$(save_loc "crypto_min_topup=20&crypto_max_topup=50")
check "valid save accepted (no invalid= in redirect)" "$(printf '%s' "$LOC" | grep -c 'invalid=')" "0"
check "  min reached the database"  "$(sq "SELECT value FROM \`system\` WHERE name='crypto_min_topup'")" "20"
check "  max reached the database"  "$(sq "SELECT value FROM \`system\` WHERE name='crypto_max_topup'")" "50"

# 2. ...and the database reaches the CUSTOMER: below-min and above-max
#    top-ups are refused (no row), an in-range one quotes with the markup.
B=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")
curl -sS -b "$JAR" -o /dev/null --data "amount=10.00" "$BASE/crypto_gateway/cryptopay/create" 2>/dev/null
check "below the saved minimum: refused, no row" "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")" "$B"
curl -sS -b "$JAR" -o /dev/null --data "amount=100.00" "$BASE/crypto_gateway/cryptopay/create" 2>/dev/null
check "above the saved maximum: refused, no row" "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")" "$B"
curl -sS -b "$JAR" -o /dev/null --data "amount=25.00" "$BASE/crypto_gateway/cryptopay/create" 2>/dev/null
check "in range: created" "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")" "$((B + 1))"
check "  saved markup applied to the quote (2.5% of 25)" \
    "$(sq "SELECT markup_amount FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN' AND requested_amount=25 ORDER BY id DESC LIMIT 1")" "0.62500"
sq "DELETE FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'"

# 3. Garbage is REFUSED LOUDLY and the stored value stands.
LOC=$(save_loc "crypto_min_topup=abc&crypto_max_topup=50")
check "non-numeric min rejected by name" "$(printf '%s' "$LOC" | grep -c 'invalid=.*crypto_min_topup')" "1"
check "  stored min untouched" "$(sq "SELECT value FROM \`system\` WHERE name='crypto_min_topup'")" "20"

# 4. A ceiling below the floor is refused as a pair.
LOC=$(save_loc "crypto_min_topup=20&crypto_max_topup=10")
check "max below min rejected by name" "$(printf '%s' "$LOC" | grep -c 'invalid=.*crypto_max_topup')" "1"
check "  stored max untouched" "$(sq "SELECT value FROM \`system\` WHERE name='crypto_max_topup'")" "50"

# 5. Empty max is a valid ceiling-off, and restore the fixture values.
LOC=$(save_loc "crypto_min_topup=5&crypto_max_topup=")
check "empty max accepted (no ceiling)" "$(printf '%s' "$LOC" | grep -c 'invalid=')" "0"
check "  restored: min 5, max empty" "$(sq "SELECT CONCAT(
    (SELECT value FROM \`system\` WHERE name='crypto_min_topup'), '/',
    (SELECT value FROM \`system\` WHERE name='crypto_max_topup'))")" "5/"

# ---------------------------------------------------------------------------
echo
echo "I. a double-click is one top-up, not two"

# Live rows 16 and 17: identical EUR 5 top-ups in the same second, one
# double-click, two pending slots burned. The duplicate guard must fold the
# second submission into the first -- same processor invoice, ONE row.

sq "DELETE FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'"

# Sequential double-click (second arrives after the first finished).
B=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")
LOC1=$(curl -sS -b "$JAR" -o /dev/null -w '%{redirect_url}' --data "amount=17.00" "$BASE/crypto_gateway/cryptopay/create" 2>/dev/null)
LOC2=$(curl -sS -b "$JAR" -o /dev/null -w '%{redirect_url}' --data "amount=17.00" "$BASE/crypto_gateway/cryptopay/create" 2>/dev/null)
check "two submits, ONE row" "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")" "$((B + 1))"
check "  first submit reached the processor page" "$([ -n "$LOC1" ] && echo yes || echo no)" "yes"
check "  second landed on the SAME processor page" "$([ "$LOC2" = "$LOC1" ] && echo yes || echo no)" "yes"
sq "DELETE FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'"

# Concurrent double-click (both in flight at once): the per-account lock is
# what makes the duplicate check honest here -- without it both requests
# pass check-then-insert and this assertion is the one that catches it.
#
# The section-C server is php -S with ONE worker, which would serialise the
# two requests and pass this test even without the lock. A multi-worker
# server (PHP_CLI_SERVER_WORKERS, PHP 7.4+) makes the concurrency real.
DCPORT=8161
CRYPTO_GATEWAY_HARNESS=1 CRYPTO_GATEWAY_STUB_SCRIPT="$STUB" PHP_CLI_SERVER_WORKERS=4 \
    php -S "$HOST:$DCPORT" -t "$APP" > "$WORK/dc_server.log" 2>&1 &
DC_SRV=$!
for i in $(seq 1 40); do curl -sS -o /dev/null "http://$HOST:$DCPORT/index.php/crypto_gateway/cryptopay/" 2>/dev/null && break; sleep 0.2; done
DCBASE="http://$HOST:$DCPORT/index.php"

B=$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")
curl -sS -b "$JAR" -o /dev/null -w '%{redirect_url}' --data "amount=18.00" "$DCBASE/crypto_gateway/cryptopay/create" 2>/dev/null > "$WORK/dc1.loc" &
DC1=$!
curl -sS -b "$JAR" -o /dev/null -w '%{redirect_url}' --data "amount=18.00" "$DCBASE/crypto_gateway/cryptopay/create" 2>/dev/null > "$WORK/dc2.loc" &
DC2=$!
wait $DC1 $DC2
kill $DC_SRV 2>/dev/null
check "concurrent double-click: ONE row" "$(sq "SELECT COUNT(*) FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'")" "$((B + 1))"
check "  both requests were answered with a destination" \
    "$([ -s "$WORK/dc1.loc" ] && [ -s "$WORK/dc2.loc" ] && echo yes || echo no)" "yes"
sq "DELETE FROM crypto_payment WHERE accountid=$ACCOUNT AND status='OPEN'"

# Canary.
if [ "${CRYPTO_GATEWAY_CANARY:-0}" = "1" ]; then
    echo
    echo "  CANARY ACTIVE -- this section MUST report failure"
    check "canary (never passes)" "harness-would-be-lying" "this-can-never-match"
fi

echo
if [ "$FAILURES" -eq 0 ]; then echo "PASS (slice 6)"; exit 0; fi
echo "FAIL (slice 6): $FAILURES assertion(s)"; exit 1
