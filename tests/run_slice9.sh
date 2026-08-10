#!/usr/bin/env bash
#
# Crypto Gateway -- slice 9: packaging.
#
# Runs INSIDE the php container. Exercises the install/uninstall SQL through
# the installer's EXACT split logic (install_sql.php mirrors addons.php), and
# proves the round trip the requirement names:
#
#   install -> credit -> uninstall -> ledger and payment_transaction rows
#   survive and balance unchanged -> reinstall -> no SQL error, no dup credit.
#
# The financial tables (crypto_credit_ledger, crypto_payment,
# crypto_webhook_event) must OUTLIVE uninstall -- they are the record of who
# paid what, and dropping them would also let a reinstall+replay double-credit.
#
# Usage: ./run_slice9.sh <app-root>
#
set -u

APP="${1:-/var/www/html/astpp}"
HERE="$(cd "$(dirname "$0")" && pwd)"
ADDON="$APP/addons/Community/crypto_gateway"
INSTALL_SQL="$ADDON/database/crypto_gateway_1.0.0.sql"
UNINSTALL_SQL="$ADDON/database/uninstall.sql"

ACCOUNT=9001
REF="testslice9credit"

FAILURES=0
check() {
    if [ "$2" = "$3" ]; then printf '  ok    %-52s %s\n' "$1" "$2"
    else printf '  FAIL  %-52s got=%s want=%s\n' "$1" "$2" "$3"; FAILURES=$((FAILURES+1)); fi
}
sq() { mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }
run_sql() { php "$HERE/install_sql.php" "$1" "$2" 2>&1; }

echo "=============================================================="
echo " slice 9 | packaging: install / uninstall / reinstall"
echo "=============================================================="

# ---------------------------------------------------------------------------
echo
echo "A. the package is shaped the way the installer expects"

check "module.xml present"        "$([ -f "$ADDON/module.xml" ] && echo yes || echo no)" "yes"
check "tech_name matches folder"  "$(grep -oE '<tech_name>[^<]+' "$ADDON/module.xml" | sed 's/<tech_name>//')" "crypto_gateway"
check "status is production"      "$(grep -oE '<status>[^<]+' "$ADDON/module.xml" | sed 's/<status>//')" "production"
check "version single-digit parts" "$(grep -oE '<version>[^<]+' "$ADDON/module.xml" | sed 's/<version>//')" "1.0.0"
check "install SQL named for the version" \
    "$([ -f "$INSTALL_SQL" ] && echo yes || echo no)" "yes"
check "payload lives under web_interface/astpp" \
    "$([ -d "$ADDON/web_interface/astpp/application/modules/crypto_gateway" ] && echo yes || echo no)" "yes"
# The installer array_pop()s the fragment after the last ; -- the file must end
# with ; then a newline, or the last statement is silently dropped.
check "install SQL ends with a terminated statement" \
    "$([ "$(tail -c 8 "$INSTALL_SQL" | tr -d '[:space:]' | tail -c 1)" = ';' ] && echo yes || echo no)" "yes"
# uninstall must DROP NOTHING -- financial records survive.
check "uninstall.sql contains no DROP" \
    "$(grep -vE '^[[:space:]]*--' "$UNINSTALL_SQL" | grep -ciE 'drop[[:space:]]+(table|database)')" "0"

# ---------------------------------------------------------------------------
echo
echo "B. install is idempotent (CREATE/INSERT IF NOT EXISTS)"

# Runs against the already-migrated dev DB, so this specifically proves the
# install SQL is safe to run over existing data -- the reinstall guarantee.
OUT=$(run_sql "$INSTALL_SQL" install)
check "install ran without error"  "$(echo "$OUT" | grep -c '^ran=')" "1"
check "  addon tables exist"       "$(sq "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='astpp' AND table_name IN ('crypto_credit_ledger','crypto_payment','crypto_webhook_event')")" "3"
check "  settings installed"       "$(sq "SELECT COUNT(*) FROM \`system\` WHERE name LIKE 'crypto_%'")" "$(sq "SELECT COUNT(DISTINCT name) FROM \`system\` WHERE name LIKE 'crypto_%'")"
check "  menu rows installed"      "$(sq "SELECT COUNT(*) FROM menu_modules WHERE module_name='crypto_gateway'")" "4"

# Run it a SECOND time: still no error, no duplicate rows.
OUT2=$(run_sql "$INSTALL_SQL" install)
check "re-running install: no error" "$(echo "$OUT2" | grep -c '^ran=')" "1"
check "  no duplicate menu rows"     "$(sq "SELECT COUNT(*) FROM menu_modules WHERE module_name='crypto_gateway'")" "4"
check "  no duplicate settings"      "$(sq "SELECT COUNT(*) FROM \`system\` WHERE name='crypto_processor'")" "1"

# ---------------------------------------------------------------------------
echo
echo "C. install -> credit -> uninstall -> financial records survive"

# A real credit through the shared path.
sq "UPDATE accounts SET balance=100.00000 WHERE id=$ACCOUNT"
sq "DELETE FROM crypto_credit_ledger WHERE processor_ref='$REF'"
sq "DELETE FROM invoice_details WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$REF')"
sq "DELETE FROM invoices WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$REF')"
sq "DELETE FROM payment_transaction WHERE transaction_id='$REF'"
( cd "$APP" && CRYPTO_GATEWAY_HARNESS=1 php index.php "crypto_gateway/cryptoharness/credit/$ACCOUNT/12.50/$REF/debugoff" ) >/dev/null 2>&1

BAL_AFTER_CREDIT=$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")
LEDGER_AFTER_CREDIT=$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$REF'")
PT_AFTER_CREDIT=$(sq "SELECT COUNT(*) FROM payment_transaction WHERE transaction_id='$REF'")
check "credit landed: balance"        "$BAL_AFTER_CREDIT" "112.50000"
check "credit landed: ledger row"     "$LEDGER_AFTER_CREDIT" "1"
check "credit landed: payment_transaction row" "$PT_AFTER_CREDIT" "1"

# Capture our menu ids BEFORE uninstall deletes the rows. The old check joined
# against menu_modules, which is empty by the time it ran -- so it passed while
# orphaned ids sat in module_permissions forever (the F1 accumulation). Verify
# against the captured ids instead.
CRYPTO_IDS=$(sq "SELECT GROUP_CONCAT(id) FROM menu_modules WHERE module_name='crypto_gateway'")
ORPHAN_COND="0"
for _id in $(echo "$CRYPTO_IDS" | tr ',' ' '); do
    ORPHAN_COND="$ORPHAN_COND OR FIND_IN_SET($_id,module_permissions)"
done

# Now UNINSTALL.
OUT=$(run_sql "$UNINSTALL_SQL" uninstall)
check "uninstall ran without error"   "$(echo "$OUT" | grep -c '^ran=')" "1"

# The record of who paid what MUST survive.
check "ledger row survived uninstall"         "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$REF'")" "1"
check "payment_transaction survived uninstall" "$(sq "SELECT COUNT(*) FROM payment_transaction WHERE transaction_id='$REF'")" "1"
check "crypto_payment table survived"          "$(sq "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='astpp' AND table_name='crypto_payment'")" "1"
check "balance unchanged by uninstall"         "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "112.50000"
# The removable things ARE removed.
check "settings removed by uninstall"          "$(sq "SELECT COUNT(*) FROM \`system\` WHERE name IN ('crypto_processor','crypto_webhook_secret')")" "0"
check "menu rows removed by uninstall"         "$(sq "SELECT COUNT(*) FROM menu_modules WHERE module_name='crypto_gateway'")" "0"
check "cron row removed by uninstall"          "$(sq "SELECT COUNT(*) FROM cron_settings WHERE name='Crypto Reconcile'")" "0"
check "userlevel refs cleaned (no orphaned ids remain)" \
    "$(sq "SELECT COUNT(*) FROM userlevels WHERE $ORPHAN_COND")" "0"

# ---------------------------------------------------------------------------
echo
echo "D. reinstall over surviving data: no error, no double credit"

OUT=$(run_sql "$INSTALL_SQL" install)
check "reinstall ran without error"   "$(echo "$OUT" | grep -c '^ran=')" "1"
# The pre-existing ledger row is untouched -- CREATE TABLE IF NOT EXISTS never
# clears data, and there is no INSERT into the financial tables.
check "still exactly one ledger row"  "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$REF'")" "1"
check "balance still 112.50000"       "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "112.50000"
check "settings back after reinstall" "$(sq "SELECT COUNT(*) FROM \`system\` WHERE name='crypto_processor'")" "1"
check "menu back after reinstall"     "$(sq "SELECT COUNT(*) FROM menu_modules WHERE module_name='crypto_gateway'")" "4"

# Defensive grant: each menu id lands ONLY in the userlevels the installer
# intends -- never leaking into another via a dangling-id collision (F1).
CP=$(sq "SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/cryptopay/'")
CS=$(sq "SELECT MAX(id) FROM menu_modules WHERE module_url='crypto_gateway/cryptosettings/'")
check "cryptopay granted to userlevel 0 only" \
    "$(sq "SELECT GROUP_CONCAT(userlevelid ORDER BY userlevelid) FROM userlevels WHERE FIND_IN_SET($CP,module_permissions)")" "0"
check "cryptosettings granted to userlevel -1 only" \
    "$(sq "SELECT GROUP_CONCAT(userlevelid ORDER BY userlevelid) FROM userlevels WHERE FIND_IN_SET($CS,module_permissions)")" "-1"

# Defensive strip: simulate the F1 collision -- inject the cryptosettings id into
# reseller (userlevel 1) as a dangling ref, reinstall, and confirm install PURGES
# it from the unintended userlevel rather than leaving reseller the secrets menu.
sq "UPDATE userlevels SET module_permissions=CONCAT_WS(',',NULLIF(module_permissions,''),$CS) WHERE userlevelid=1 AND NOT FIND_IN_SET($CS,module_permissions)"
run_sql "$INSTALL_SQL" install >/dev/null
check "install purges a colliding id from an unintended userlevel" \
    "$(sq "SELECT COUNT(*) FROM userlevels WHERE userlevelid=1 AND FIND_IN_SET($CS,module_permissions)")" "0"
check "  and keeps it on the intended one"    \
    "$(sq "SELECT COUNT(*) FROM userlevels WHERE userlevelid=-1 AND FIND_IN_SET($CS,module_permissions)")" "1"

# A webhook replay of the surviving credit must still be absorbed, not
# re-credited -- the idempotency key outlived the reinstall.
( cd "$APP" && CRYPTO_GATEWAY_HARNESS=1 php index.php "crypto_gateway/cryptoharness/credit/$ACCOUNT/12.50/$REF/debugoff" ) >/dev/null 2>&1
check "replay after reinstall is absorbed" "$(sq "SELECT COUNT(*) FROM crypto_credit_ledger WHERE processor_ref='$REF'")" "1"
check "  balance still moved only once"    "$(sq "SELECT balance FROM accounts WHERE id=$ACCOUNT")" "112.50000"

sq "DELETE FROM crypto_credit_ledger WHERE processor_ref='$REF'"
sq "DELETE FROM invoice_details WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$REF')"
sq "DELETE FROM invoices WHERE payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id='$REF')"
sq "DELETE FROM payment_transaction WHERE transaction_id='$REF'"

# ---------------------------------------------------------------------------
if [ "${CRYPTO_GATEWAY_CANARY:-0}" = "1" ]; then
    echo
    echo "  CANARY ACTIVE -- this section MUST report failure"
    check "canary (never passes)" "harness-would-be-lying" "this-can-never-match"
fi

echo
if [ "$FAILURES" -eq 0 ]; then echo "PASS (slice 9)"; exit 0; fi
echo "FAIL (slice 9): $FAILURES assertion(s)"; exit 1
