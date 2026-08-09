#!/usr/bin/env bash
#
# Crypto Gateway -- one-command dev environment and slice 1 verification.
#
#   ./run_docker.sh            bring up, install, lint, run the full matrix
#   ./run_docker.sh --reset    destroy volumes first, for a clean schema import
#   ./run_docker.sh --down     tear down and stop
#
# Brings up PHP 7.4 + MySQL 8, imports the V6 schema, the add-on tables and the
# test fixture, lints every file in the add-on, then runs all three required
# configurations: db_debug FALSE, db_debug TRUE, and fault injection.
#
set -u

# Docker Desktop on Windows needs native paths, and MSYS must be stopped from
# rewriting container-side absolute paths into host ones.
export MSYS_NO_PATHCONV=1

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT_POSIX="$(cd "$HERE/../../../../../.." && pwd)"

# The docker CLI is a native Windows binary under Git Bash, so any HOST path
# handed to it must be native too -- and MSYS_NO_PATHCONV=1, which we need so
# that container-side absolute paths survive unmangled, also stops the shell
# doing that conversion for us. `pwd -W` gives the native form where it exists
# and is simply absent on Linux and macOS, where the POSIX path is already
# correct.
native() { ( cd "$1" && { pwd -W 2>/dev/null || pwd; } ); }

ASTPP_REPO_ROOT="$(native "$ROOT_POSIX")"
HERE_NATIVE="$(native "$HERE")"
export ASTPP_REPO_ROOT

COMPOSE="docker compose -f $HERE_NATIVE/docker/docker-compose.yml"
ACCOUNT=9001
APP=/var/www/html/astpp

say() { printf '\n\033[1m== %s\033[0m\n' "$1"; }
dc()  { $COMPOSE "$@"; }
sql() { dc exec -T php mysql -h db -uastpp -pastpp astpp -N -B -e "$1" 2>/dev/null; }

if [ "${1:-}" = "--down" ]; then dc down -v; exit 0; fi

say "repo root"
echo "$ASTPP_REPO_ROOT"
[ -f "$ROOT_POSIX/database/astpp-6.0.sql" ] || { echo "error: schema not found; wrong repo root" >&2; exit 1; }

if [ "${1:-}" = "--reset" ]; then say "destroying previous volumes"; dc down -v; fi

say "building and starting containers"
dc up -d --build || exit 1

say "waiting for schema import"
# The sentinel is the last file MySQL's entrypoint runs, so its presence means
# schema, add-on tables and fixture all landed. Polling beats sleeping: the V6
# dump is 1.5 MB and import time varies.
for i in $(seq 1 180); do
    if [ "$(sql 'SELECT COUNT(*) FROM crypto_harness_ready' || true)" = "1" ]; then
        echo "ready after ${i}0s"; break
    fi
    printf '.'; sleep 10
    if [ "$i" = "180" ]; then echo; echo "error: import did not finish" >&2; dc logs db | tail -40; exit 1; fi
done

say "environment"
dc exec -T php php -r 'printf("PHP %s\nmysqli %s\ngettext %s\nbcmath %s\n", PHP_VERSION,
    extension_loaded("mysqli")?"yes":"NO", extension_loaded("gettext")?"yes":"NO",
    extension_loaded("bcmath")?"yes":"NO");'
echo "MySQL $(sql 'SELECT VERSION()')  sql_mode='$(sql 'SELECT @@sql_mode')'"

say "verifying fixture"
FIX=$(sql "SELECT CONCAT_WS(' ', id, number, type, posttoexternal, deleted, currency_id) FROM accounts WHERE id=$ACCOUNT")
if [ -z "$FIX" ]; then echo "error: fixture account $ACCOUNT missing" >&2; exit 1; fi
echo "account: $FIX  (id number type posttoexternal deleted currency_id)"
echo "base_currency: $(sql "SELECT value FROM system WHERE name='base_currency'")"
echo "addon tables: $(sql "SELECT GROUP_CONCAT(table_name) FROM information_schema.tables WHERE table_schema='astpp' AND table_name LIKE 'crypto%'")"
echo "uq_credit_once: $(sql "SELECT CONCAT(non_unique,':',GROUP_CONCAT(column_name ORDER BY seq_in_index)) FROM information_schema.statistics WHERE table_schema='astpp' AND table_name='crypto_credit_ledger' AND index_name='uq_credit_once'")"

say "php -l on every add-on file"
LINT=0
for f in $(dc exec -T php find /var/www/html/astpp/addons/Community/crypto_gateway -name '*.php' | tr -d '\r'); do
    if OUT=$(dc exec -T php php -l "$f" 2>&1); then
        printf '  ok    %s\n' "${f##*/}"
    else
        printf '  FAIL  %s\n%s\n' "${f##*/}" "$OUT"; LINT=$((LINT+1))
    fi
done
[ "$LINT" -eq 0 ] || { echo "lint failed"; exit 1; }

FAILED=0
run() { dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash \
        /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_slice1.sh \
        "$APP" "$ACCOUNT" "$1" "$2" "$3" || FAILED=$((FAILED+1)); }

say "run 1/3 -- db_debug FALSE"
run run-a debugoff credit

say "run 2/3 -- db_debug TRUE"
run run-b debugon credit

say "run 3/3 -- fault injection, db_debug TRUE"
# Hide invoice_details so the chain fails AFTER the gate has been passed. This
# proves the transaction unwinds rather than leaving a ledger row with no
# credit, and that db_debug=TRUE does not escape as an HTML error page.
sql "RENAME TABLE invoice_details TO invoice_details_hidden" >/dev/null
run run-c debugon rollback
sql "RENAME TABLE invoice_details_hidden TO invoice_details" >/dev/null
echo "invoice_details restored: $(sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='astpp' AND table_name='invoice_details'")"

say "slice 2 -- webhook endpoint"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_slice2.sh "$APP" || FAILED=$((FAILED+1))

say "slice 3 -- Paymento adapter"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_slice3.sh || FAILED=$((FAILED+1))

say "slice 8 -- second adapter, factory, confirmation basis"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_slice8.sh || FAILED=$((FAILED+1))

say "slice 4 -- customer flow"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY -e NOWPAYMENTS_SANDBOX_API_KEY -e NOWPAYMENTS_SANDBOX_IPN_SECRET -e CRYPTO_GATEWAY_PUBLIC_CALLBACK_URL php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_slice4.sh "$APP" || FAILED=$((FAILED+1))

say "slice 7 -- reconciler"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_slice7.sh "$APP" || FAILED=$((FAILED+1))

say "slice 6 -- surfaces + customer journey"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_slice6.sh "$APP" || FAILED=$((FAILED+1))

say "slice 9 -- packaging"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_slice9.sh "$APP" || FAILED=$((FAILED+1))

say "slice 10 -- routes resolve + pages render"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_render.sh "$APP" || FAILED=$((FAILED+1))

say "slice 11 -- access-control gate (every controller/method x every role)"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_access_review.sh "$APP" || FAILED=$((FAILED+1))

say "slice 12 -- processor-fails-at-quote-time (ext audit + FAILED path + cap/list)"
dc exec -T -e CRYPTO_GATEWAY_HARNESS=1 -e CRYPTO_GATEWAY_CANARY php bash /var/www/html/astpp/addons/Community/crypto_gateway/tests/run_slice12.sh "$APP" || FAILED=$((FAILED+1))

say "packaging -- release tarball contains ONLY what ships (host-side)"
# Runs on the host: it assembles the shipped subset from the repo tree and
# asserts the harness, tests/, docker config and internal docs are excluded.
bash "$HERE/build_release.sh" || FAILED=$((FAILED+1))

say "result"
if [ "$FAILED" -eq 0 ]; then echo "ALL SLICES PASS (1: idempotency, 2: webhook, 3: Paymento, 8: NOWPayments+factory, 4: customer flow, 6: surfaces, 7: reconciler, 9: packaging, 10: routes+render, 11: access-control, 12: quote-failure path) + release packaging"; exit 0; fi
echo "$FAILED check group(s) FAILED"; exit 1
