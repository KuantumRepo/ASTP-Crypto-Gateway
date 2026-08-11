#!/usr/bin/env bash
#
# Crypto Gateway -- clean-room install proof.
#
# Runs on the HOST (drives docker compose). Brings up an isolated environment
# with a base-schema-only database and a fresh ASTPP app that does NOT contain
# the add-on module, then installs the package the way an operator does: by
# clicking Install in the admin panel (there is no upload UI in ASTPP -- the
# folder is placed on disk, then addons/addons_install is triggered). Finally
# it runs the money-path slices against that real install.
#
# The point: everything else was verified against a dev tree we mount the
# module into and pre-load the SQL for. The thing that actually ships is a
# folder someone installs. This is the only test that exercises the real
# installer -- the /bin/cp file copy and the transaction-wrapped SQL run in
# application/modules/addons/controllers/addons.php.
#
#   ./run_clean_install.sh
#
set -u

export MSYS_NO_PATHCONV=1
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT_POSIX="$(cd "$HERE/../../../../../.." && pwd)"
native() { ( cd "$1" && { pwd -W 2>/dev/null || pwd; } ); }
export ASTPP_REPO_ROOT="$(native "$ROOT_POSIX")"
HERE_NATIVE="$(native "$HERE")"

COMPOSE="docker compose -p cryptoclean -f $HERE_NATIVE/docker/docker-compose.clean.yml"
APP=/var/www/html/astpp
PORT=8160
HOST=127.0.0.1
BASE="http://$HOST:$PORT/index.php"
PRIVATE_KEY='dev-private-key-not-a-secret'
ADMIN_PW='Cl3an-Room-Adm1n'

FAILURES=0
check() {
    if [ "$2" = "$3" ]; then printf '  ok    %-54s %s\n' "$1" "$2"
    else printf '  FAIL  %-54s got=%s want=%s\n' "$1" "$2" "$3"; FAILURES=$((FAILURES+1)); fi
}
dc()  { $COMPOSE "$@"; }
inphp() { dc exec -T php sh -c "$1" 2>&1 | grep -av "^time="; }
sq()  { dc exec -T php mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }

echo "=============================================================="
echo " clean-room install | real ASTPP addon installer"
echo "=============================================================="

if [ "${1:-}" = "--down" ]; then dc down -v; exit 0; fi

echo "== up (base schema only, no addon)"
dc down -v >/dev/null 2>&1
dc up -d --build >/dev/null 2>&1 || { echo "compose up failed"; exit 1; }

# Wait for the DB.
for i in $(seq 1 60); do
    [ "$(sq 'SELECT 1' 2>/dev/null)" = "1" ] && break
    sleep 2
    [ "$i" = "60" ] && { echo "db never came up"; dc logs db | tail -20; exit 1; }
done

# ---------------------------------------------------------------------------
echo
echo "A. the starting point really is clean"

# Copy a fresh app OUT of the read-only repo into a writable location the
# installer can modify. This app has the addon FOLDER (under addons/) but the
# module is NOT in application/modules -- that is what the installer must copy.
inphp "mkdir -p $APP && cp -a /repo/web_interface/astpp/. $APP/ && echo copied" >/dev/null

check "addon tables absent before install" \
    "$(sq "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='astpp' AND table_name IN ('crypto_credit_ledger','crypto_payment','crypto_webhook_event')")" "0"
check "module NOT in the live tree before install" \
    "$(inphp "test -f $APP/application/modules/crypto_gateway/controllers/cryptowebhook.php && echo present || echo absent")" "absent"
check "addon FOLDER present to be installed" \
    "$(inphp "test -f $APP/addons/Community/crypto_gateway/module.xml && echo yes || echo no")" "yes"
check "no addon settings before install" \
    "$(sq "SELECT COUNT(*) FROM \`system\` WHERE name LIKE 'crypto_%'")" "0"
check "no addons-table row before install" \
    "$(sq "SELECT COUNT(*) FROM addons WHERE package_name='crypto_gateway'")" "0"

# ---------------------------------------------------------------------------
echo
echo "B. install as an operator does: log in as admin, click Install"

# Set the admin (id 1) password the way ASTPP encodes it (openssl BF-ECB with
# the config private_key, then its base64 variant), so a real HTTP login works.
ENC=$(inphp "php -r '
\$iv = openssl_cipher_iv_length(\"BF-ECB\");
\$e = openssl_encrypt(\"$ADMIN_PW\", \"BF-ECB\", \"$PRIVATE_KEY\", OPENSSL_RAW_DATA, \$iv > 0 ? openssl_random_pseudo_bytes(\$iv) : \"\");
\$e = base64_encode(\$e);
echo str_replace(array(\"+\",\"/\",\"=\"), array(\"-\",\"\\\$\",\"\"), \$e);
'")
sq "UPDATE accounts SET password='$ENC' WHERE id=1"
ADMIN_NUM=$(sq "SELECT number FROM accounts WHERE id=1")

# Serve the clean app.
dc exec -T -d php sh -c "cd $APP && php -S 0.0.0.0:$PORT -t $APP > /tmp/clean_srv.log 2>&1"
sleep 3
dc exec -T php sh -c "curl -sS -o /dev/null http://127.0.0.1:$PORT/index.php/login/login" >/dev/null 2>&1

# Log in as admin, inside the container (the server binds inside it).
LOGIN=$(inphp "
  J=/tmp/admin.jar
  curl -sS -c \$J -o /dev/null 'http://127.0.0.1:$PORT/index.php/login/login'
  curl -sS -b \$J -c \$J -o /dev/null --data 'username=$ADMIN_NUM&password=$ADMIN_PW' 'http://127.0.0.1:$PORT/index.php/login/login/'
  # Confirm the session by loading an admin-only page.
  curl -sS -b \$J -o /dev/null -w '%{http_code}' 'http://127.0.0.1:$PORT/index.php/addons/addons_list/Community'
")
check "admin session established" "$LOGIN" "200"

# Click Install: the real installer copies files and runs the SQL. Installed
# AS 1.0.0 first, deliberately -- that is the exact state of the live server
# before this release, and it lets the UPGRADE walker be exercised for real
# below instead of trusted on inspection.
INSTALL_OUT=$(inphp "
  J=/tmp/admin.jar
  curl -sS -b \$J 'http://127.0.0.1:$PORT/index.php/addons/addons_install/Community/crypto_gateway/install/1.0.0/0.0.0'
")
# The installer echoes progress; a fatal SQL error prints 'Error Code'.
check "installer reported no SQL error" \
    "$(printf '%s' "$INSTALL_OUT" | grep -ciE 'Error Code|Unable to copy')" "0"

# The 1.0.0 state the live deployment is actually in: no fee-bearer setting,
# reconcile cron present but DISABLED. These absences are what 1.0.1 fixes.
check "1.0.0 state: fee-bearer setting absent" \
    "$(sq "SELECT COUNT(*) FROM \`system\` WHERE name='crypto_fee_paid_by_user'")" "0"
check "1.0.0 state: reconcile cron disabled" \
    "$(sq "SELECT status FROM cron_settings WHERE name='Crypto Reconcile'")" "0"

# ---------------------------------------------------------------------------
echo
echo "B2. upgrade 1.0.0 -> current through the REAL walker"

# addons.php strips the dots and iterates 101..1xx, importing each
# database/crypto_gateway_<v>.sql that exists (1.0.1 has one; a code-only
# release like 1.0.2 deliberately has none and is skipped by the
# file_exists guard). This is the code path the live server takes, run here
# rather than reasoned about: the walker's version arithmetic
# (str_replace + str_split) is exactly the kind of thing that breaks on
# inspection-proof-only changes.
UPDATE_OUT=$(inphp "
  J=/tmp/admin.jar
  curl -sS -b \$J 'http://127.0.0.1:$PORT/index.php/addons/addons_install/Community/crypto_gateway/update/1.0.2/1.0.0'
")
check "updater reported no SQL error" \
    "$(printf '%s' "$UPDATE_OUT" | grep -ciE 'Error Code|Unable to copy')" "0"
check "delta applied: fee-bearer setting present, ON" \
    "$(sq "SELECT value FROM \`system\` WHERE name='crypto_fee_paid_by_user'")" "1"
check "delta applied: unverified-alert watermark present" \
    "$(sq "SELECT value FROM \`system\` WHERE name='crypto_unverified_notify_watermark'")" "0"
check "delta applied: unverified-alert template present" \
    "$(sq "SELECT COUNT(*) FROM default_templates WHERE name='crypto_unverified_alert'")" "1"
check "delta applied: reconcile cron now ENABLED" \
    "$(sq "SELECT status FROM cron_settings WHERE name='Crypto Reconcile'")" "1"

# ---------------------------------------------------------------------------
echo
echo "C. the install actually happened -- files AND schema AND registration"

check "module copied into the live tree" \
    "$(inphp "test -f $APP/application/modules/crypto_gateway/controllers/cryptowebhook.php && echo yes || echo no")" "yes"
check "early-buffer config copied into place" \
    "$(inphp "test -f $APP/application/config/addons/crypto_gateway/constants.php && echo yes || echo no")" "yes"
check "addon tables created by the installer" \
    "$(sq "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='astpp' AND table_name IN ('crypto_credit_ledger','crypto_payment','crypto_webhook_event')")" "3"
check "settings installed" \
    "$(sq "SELECT COUNT(*) FROM \`system\` WHERE name='crypto_processor'")" "1"
check "menu rows installed" \
    "$(sq "SELECT COUNT(*) FROM menu_modules WHERE module_name='crypto_gateway'")" "4"
check "cron row installed" \
    "$(sq "SELECT COUNT(*) FROM cron_settings WHERE name='Crypto Reconcile'")" "1"
check "email template installed" \
    "$(sq "SELECT COUNT(*) FROM default_templates WHERE name='crypto_review_alert'")" "1"
# The installer records the package in the addons table -- this is install state.
check "addons-table row written" \
    "$(sq "SELECT COUNT(*) FROM addons WHERE package_name='crypto_gateway'")" "1"
check "  with the upgraded version" \
    "$(sq "SELECT version FROM addons WHERE package_name='crypto_gateway'")" "1.0.2"
check "  and a non-empty file manifest" \
    "$(sq "SELECT LENGTH(files) > 2 FROM addons WHERE package_name='crypto_gateway'")" "1"

# ---------------------------------------------------------------------------
echo
echo "D. the money path works on the clean install"

# Load the fixture as test scaffolding (accounts 9001/9002), then run the
# core money-path slices against the real install.
dc exec -T php sh -c "mysql -h db -uastpp -pastpp astpp < $APP/addons/Community/crypto_gateway/tests/docker/initdb/04-fixture.sql" 2>/dev/null
# The fixture references permissions; give the customers a resolvable one.
sq "UPDATE accounts SET permission_id=(SELECT id FROM permissions ORDER BY id LIMIT 1) WHERE id IN (9001,9002)"
check "fixture account present" "$(sq "SELECT COUNT(*) FROM accounts WHERE id=9001")" "1"

# Kill the admin server; the slice scripts start their own.
inphp "for d in /proc/[0-9]*; do c=\$(tr '\0' ' ' < \$d/cmdline 2>/dev/null); case \"\$c\" in *'php -S'*) kill \${d#/proc/} 2>/dev/null;; esac; done; true" >/dev/null

for slice in run_slice1_wrap run_slice2 run_slice7; do
    if [ "$slice" = "run_slice1_wrap" ]; then
        echo "  -- slice 1 (idempotency) --"
        R=$(inphp "cd $APP && CRYPTO_GATEWAY_HARNESS=1 bash $APP/addons/Community/crypto_gateway/tests/run_slice1.sh $APP 9001 clean debugoff credit | tail -3")
        printf '%s\n' "$R" | sed 's/^/     /'
        check "slice 1 credited on the clean install" "$(printf '%s' "$R" | grep -c 'PASS (debugoff/credit)')" "1"
    else
        echo "  -- $slice --"
        R=$(inphp "cd $APP && CRYPTO_GATEWAY_HARNESS=1 bash $APP/addons/Community/crypto_gateway/tests/$slice.sh $APP 2>&1 | grep -E '^(PASS|FAIL)'")
        printf '%s\n' "$R" | sed 's/^/     /'
        check "$slice passed on the clean install" "$(printf '%s' "$R" | grep -c '^PASS')" "1"
    fi
done

# ---------------------------------------------------------------------------
echo
if [ "$FAILURES" -eq 0 ]; then
    echo "PASS (clean-room install)"
    dc down -v >/dev/null 2>&1
    exit 0
fi
echo "FAIL (clean-room install): $FAILURES assertion(s)"
echo "(environment left up for inspection; ./run_clean_install.sh --down to tear down)"
exit 1
