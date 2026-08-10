# Slice 1 — idempotency core

(Slice 2, the webhook endpoint, is documented at the end of this file.)

Scope: the credit gate and nothing else. No processor, no HTTP, no views, no
customer flow. This is the piece everything later has to be correct *around*,
so it is provable before a single line of Paymento code exists.

Delivered:

| Path | What |
|---|---|
| `database/crypto_gateway_1.0.3.sql` | `crypto_credit_ledger`, `crypto_payment` |
| `database/uninstall.sql` | drops nothing, on purpose |
| `libraries/Crypto_processor.php` | interface + value objects |
| `libraries/Crypto_credit.php` | **the gate** |
| `libraries/Stub_processor.php` | scripted processor for later slices |
| `controllers/cryptoharness.php` | CLI-only test worker |
| `tests/run_slice1.sh` | the matrix |

The design rationale is in the header comment of `Crypto_credit.php`. Read it
before changing anything in that file.

## Prerequisites

- A **development** ASTPP deployment. `application/config/config.php:20` calls
  `parse_ini_file("/var/lib/astpp/astpp-config.conf")` unconditionally, so the
  app will not boot anywhere that file is absent. This cannot be run on a bare
  workstation.
- PHP CLI on that host, and the app root reachable (`<app>/index.php`).
- An existing, non-deleted, **prepaid** (`posttoexternal = 0`) customer
  account. **Its balance will be overwritten.**

Never point this at production. The harness writes to `accounts.balance`.

## Install

Either install the add-on through **Settings → Add-ons** in the admin UI, or,
for faster iteration during development, copy the module tree in place and run
the SQL by hand:

```sh
cp -r addons/Community/crypto_gateway/web_interface/astpp/. /var/www/html/astpp/
mysql <yourdb> < addons/Community/crypto_gateway/database/crypto_gateway_1.0.3.sql
```

The SQL is `CREATE TABLE IF NOT EXISTS`, so re-running it is safe.

## Run

```sh
cd addons/Community/crypto_gateway/tests
chmod +x run_slice1.sh
./run_slice1.sh /var/www/html/astpp 5 run-a
```

20 sequential deliveries plus 10 concurrent ones of the same reference, then
asserts exactly one credit. The concurrent leg is the one that matters: a
sequential replay only proves the code read a row and made a decision, whereas
concurrent replays prove InnoDB refused the second insert.

## The db_debug matrix — both runs are required

CodeIgniter 2.1 has two completely different failure modes
(`system/database/DB_driver.php:301-336`):

- `db_debug = TRUE` → error page echoed, `exit()` called mid-request
- `db_debug = FALSE` → query returns `FALSE`, execution silently continues

The original gate design assumed an exception would be thrown. Neither mode
throws, which is why `Crypto_credit` forces `db_debug` to `FALSE` for the
duration of the call and uses `INSERT IGNORE` + `affected_rows()` — an
approach that takes no error path at all, so the setting cannot change the
outcome.

Run the matrix with each setting in `application/config/database.php`:

```
$db['default']['db_debug'] = TRUE;     ./run_slice1.sh ... run-debug-on
$db['default']['db_debug'] = FALSE;    ./run_slice1.sh ... run-debug-off
```

Both must print `PASS`, with identical assertion values. The script reports the
`db_debug` it observed in the running app so the two runs can be told apart.

## Fault injection — proving rollback

This one is manual, because it needs a DDL change the runner deliberately has
no credentials for. It forces a failure *after* the gate has been passed, and
proves the transaction unwinds rather than leaving a ledger row with no credit.

```sql
RENAME TABLE invoice_details TO invoice_details_hidden;
```

Then, with **`db_debug = TRUE`** (the harder case — this is the mode that would
normally `exit()` mid-request):

```sh
./run_slice1.sh /var/www/html/astpp 5 run-fault
```

Expected:

- every delivery returns `outcome=RETRYABLE`, detail
  `invoice_details_row_count_not_one` or `write_query_failed`
- `ledger_rows=0` — the gate insert was rolled back with everything else
- `balance` unchanged at `100.00000`
- **no HTML error page in the output** — that is the proof `db_debug` was
  neutralised; without it CodeIgniter would have echoed one and exited

Restore immediately:

```sql
RENAME TABLE invoice_details_hidden TO invoice_details;
```

Then re-run the normal matrix to confirm a clean credit still succeeds.

## Definition of done

Slice 1 is done when all three runs pass: `db_debug = TRUE`, `db_debug = FALSE`,
and the fault-injection run. Not when the code looks right.

## Safety notes

`Cryptoharness` moves money, so it carries two independent guards:

1. **CLI only.** Over HTTP the SAPI is `apache2handler` / `fpm` / `cgi`, never
   `cli`, so a web request exits before reaching any method body. This alone
   makes it unreachable in production.
2. **`CRYPTO_GATEWAY_HARNESS=1`** must be in the environment.

`purge` additionally refuses any reference not beginning with `test`, so it
cannot be aimed at a real payment.

Slice 9 decides whether the harness ships in the released package at all; it is
kept in the module for now so the matrix can be re-run after every later slice.

---

# Slice 10 — routes resolve, and pages actually render

`run_render.sh` (+ `route_resolve_probe.php`), run by `run_docker.sh` after
slice 9. This is the only test that resolves an installed URL through the router
and renders a page over HTTP with a real session; every earlier slice exercised
controller classes directly.

**Part 1.** Every `menu_modules` and `cron_settings` URL the installer writes
must resolve, the `MX_Router::locate()` way, to a controller FILE at the exact
case used (case-sensitive on the Linux image — this is where a mis-cased
controller 404s) and a public, routable method on it. Driven by the install SQL,
so a new menu/cron row without a matching controller+method fails here.

**Part 2.** Logs in a real admin and a real customer over HTTP and fetches each
page, asserting the RIGHT status for the role and, for a 200, the content that
page should render — each positive paired with a marker that must be ABSENT, so
a blank or errored page cannot pass. It guards the settings-page regression
(processor selector present, `class='sidemenu'` settings sidebar absent) and the
role boundaries both ways (customer pages bounce an admin; the secrets page and
the payments grid bounce a customer). See DECISIONS.md entry 27 for the two bugs
it caught.

**Done when** part 1 resolves every route and part 2's full matrix is green; the
canary (`CRYPTO_GATEWAY_CANARY=1`) must turn both parts red.

---

# Slice 11 — access-control gate

`run_access_review.sh`, run by `run_docker.sh` after slice 10. For every
controller and public method, as anonymous / customer(0) / reseller(1) /
sub-admin(2) / super-admin(-1): a real HTTP request proves the intended answer.
It creates the two roles the seed lacks (reseller, sub-admin), logs each in, and
prints a status matrix plus explicit assertions:

- **F1 regression** — the secrets page (`cryptosettings`) is **super-admin only**;
  a reseller must be bounced. The controllers check the role positively and never
  trust ASTPP's menu ACL (which fails open for resellers — DECISIONS.md entry 28).
- **F3 regression** — the search/clearsearch methods carry their own role guard.
- **Reconcile secret** — the installer generated one, the cron URL carries it, and
  `run()` over HTTP refuses no-secret and wrong-secret (constant-time), runs on the
  right one.
- **Harness inert** — anonymous/customer HTTP calls to `setpassword`/`setbalance`/
  `credit` change nothing.
- **IDOR** — 9001 cannot resume or cancel 9002's pending top-up; 9002 can cancel
  its own (so the negative is real).

**Done when** every assertion holds; the canary (`CRYPTO_GATEWAY_CANARY=1`) must
turn it red.

# Slice 12 — the processor-fails-at-quote-time path

`run_slice12.sh` (+ `ext_audit_probe.php`), run by `run_docker.sh` after slice
11. Every earlier slice assumed `create_charge` succeeds; the real server proved
what happens when it does not (a 403 INVALID_API_KEY from a sandbox key used
against the live API). Parts:

- **A — extension audit** (`ext_audit_probe.php`): statically asserts the add-on
  calls nothing from an undeclared PHP extension. Driven by
  `Crypto_processor_factory::required_extensions()` (bcmath, curl), plus ASTPP's
  baseline (gettext) and guarded optionals (mbstring). This is the regression
  guard the bcmath dependency never had — bcmath is not core, ASTPP does not
  install it, and only the dev Docker image was hiding it.
- **B — the FAILED row**: a failed `create_charge` marks its row `FAILED` in the
  same request (not left `OPEN`), records the real cause in `review_reason`, and
  releases the collision key and cap slot. Driven by a harness-gated
  `create_charge` failure hook on the stub.
- **C — cap ↔ list agree**: paired positive — three *successful* top-ups block
  the fourth, and all three are visible/cancellable in the pending list. The cap
  count and the pending list read one definition (`status='OPEN'`).
- **D — detection reaches eyes**: the admin Crypto Payments grid shows the FAILED
  rows with `INVALID_API_KEY` and a NEEDS REVIEW badge.

**Done when** all parts pass; the canary (`CRYPTO_GATEWAY_CANARY=1`) turns both
the probe and the script red.

## Packaging — `build_release.sh`

Builds the release tarball containing ONLY what ships and self-verifies the
exclusions: no `cryptoharness.php`, no `tests/`, no docker config, no dev keys,
no internal docs, and every shipped `.php` is BASEPATH-guarded or a view. Run by
`run_docker.sh` (host-side) after the slices. This is the fix for the dev tree
being fetchable — the hazard is not in the artifact, so it cannot be served.

---

# Slice 2 — the webhook endpoint

`run_slice2.sh`, run automatically by `run_docker.sh` after the slice 1 matrix.

Three properties, each proved by measurement rather than by reading the code.

## A. Indistinguishable responses

A good signature, a forged signature, an absent signature, and an unknown
sub-path under the webhook prefix must all produce byte-identical responses,
headers included. The test captures each full response with `curl -i` and
compares them with `cmp`. Only `Date:` is normalised — it cannot be constant
across separate requests — and every other byte must match.

`_remap()` is what makes the unknown sub-path case work. CodeIgniter answers a
call to a method that does not exist with `show_404()`, which emits a styled
HTML page under a 404 status; `_remap()` intercepts every sub-path before
routing can decide anything is missing.

Identical responses are necessary but not sufficient, and the first version of
this test passed for entirely the wrong reason: **all four responses were
identical because none of them was under the add-on's control**. PHP's default
`Content-type: text/html` and three bytes of stray whitespace, four times over.
So the suite also asserts that the headers are the ones the add-on actually set
(`Content-Type: text/plain`, `Content-Length: 0`, `Cache-Control: no-store`, no
`X-Powered-By`). "Constant because we made it so" must not be able to regress
into "constant because PHP defaulted it".

### output_buffering is mandatory, not tuning

That failure exposed a real deployment requirement.

ASTPP's bootstrap emits stray bytes before any controller is constructed:
`application/hooks/router.php` ends with a newline *after* its closing tag, and
several `application/config` files do the same. With `output_buffering` off,
those bytes flush immediately, which commits PHP's default headers — so the
webhook controller finds `headers_sent()` already true and cannot set its own.

These are core files, so the add-on cannot fix them at source. It discards
buffered output before responding, and logs an error if it finds headers already
sent. The test image sets `output_buffering = 4096` in
`docker/crypto-gateway.ini`, which is the value `php.ini-production` ships with,
so the common deployment already satisfies this.

**Any deployment of this add-on needs `output_buffering` enabled.** Without it
the endpoint still functions, but its responses are no longer constant and the
indistinguishability guarantee is gone.

## B. Account binding

A validly signed body that names a different account, and a different amount,
must credit only what `crypto_payment` records.

The body is authenticated, not authoritative. A signed body still only
*describes* a payment; it does not get to nominate whose balance moves. That
binding was fixed when the charge was opened. There is no code path in the
controller that reads an account from the body.

The test signs a body naming account 9002 and an amount of 9999.00, then asserts
9001 was credited exactly `requested_amount`, that 9002 is untouched, and that
the ledger row is keyed to 9001. It then replays the same signed delivery and
asserts the slice 1 gate absorbs it as `ALREADY_CREDITED` with no further
balance movement.

## C. Limiter ordering

A rate-limited request must be rejected before the add-on issues any query and
before the processor is contacted.

**This is not the same as "before any DB lookup", and the difference is worth
stating plainly.** ASTPP's `pre_system` hook (`application/hooks/router.php:6-50`)
queries `invoice_conf` on every HTTP request, and `addons` and `domains` on
some, before any controller exists. That is core behaviour and out of the
add-on's reach. What is in reach, and what is asserted, is that the *add-on*
performs zero queries and zero processor calls before the limiter has passed the
request.

The controller counts both and writes them to a probe file named by
`CRYPTO_GATEWAY_PROBE`. That channel is deliberately out-of-band: instrumenting
the response would perturb property A. It is inert unless
`CRYPTO_GATEWAY_HARNESS=1`.

The rate-limited response is compared against the good one too — being rate
limited must not be observable either. The consequence, accepted deliberately,
is that a limited delivery is answered `200` and the processor stops retrying;
returning `429` would leak the limiter's existence and let an attacker map the
threshold. Recovery is by reconciliation rather than redelivery, which the
design already requires: a webhook body is only a signal that something changed,
and authoritative state always comes from `fetch_state()`.

The suite also asserts the limiter passed traffic right up to the cap. A limiter
that blocked everything from the first request would satisfy every other check
in this section while being useless.

## Not yet built

`uninstall.sql` forward-references two things this slice does not provide:
the `crypto_webhook_event` audit table and the `Crypto Reconcile` cron row.
Both belong to the reconciliation work.

---

# Runbook: the canary

The suite can tell you a test failed. It cannot, on its own, tell you whether a
reported PASS means anything. The canary is how you check that.

```
# Normal run -- must PASS
./run_docker.sh

# Canary run -- must FAIL, every section, non-zero exit
CRYPTO_GATEWAY_CANARY=1 ./run_docker.sh
```

`CRYPTO_GATEWAY_CANARY=1` injects one deliberately impossible assertion into
every runner and every probe. Expected output:

```
FAIL (debugoff/credit): 1 assertion(s)
FAIL (debugon/credit): 1 assertion(s)
FAIL (debugon/rollback): 1 assertion(s)
FAIL (slice 2): 1 assertion(s)
FAIL (slice 3 adapter): 1 assertion(s)
FAIL (slice 8): 1 assertion(s)
FAIL (slice 4): 2 assertion(s)
7 check group(s) FAILED
```

**If any section reports PASS with the canary active, that section's result is
worthless and nothing it claims should be believed until you know why.**

Run the canary whenever you change how the suite reports (a new runner, a new
probe, wiring in `run_docker.sh`, anything touching exit codes). Not after
changing what it tests -- after changing how it *tells you*.

## This is not hypothetical

The canary caught a live problem on its first run, and it was the canary's own
installation. The condition had been inserted by a script that interpolated
`${CRYPTO_GATEWAY_CANARY:-0}` before writing it, producing:

```bash
if [ "-e" = "1" ]; then     # never true
```

Slices 1 and 2 reported PASS with the canary active. Had it been wired in
quietly and never exercised, the canary would itself have been the thing
providing false assurance.

That is the third harness-level failure in this project, after four responses
that were identical for the wrong reason and a pipeline that discarded a probe's
exit status. The pattern is consistent: **the harness fails in ways that look
like success**, which is why it needs a test of its own.

## Sandbox credentials

Read from the environment only. Never write them to a file in this repository.

```
export NOWPAYMENTS_SANDBOX_API_KEY=...        # from account-sandbox.nowpayments.io
export NOWPAYMENTS_SANDBOX_IPN_SECRET=...     # Settings -> IPN, a DIFFERENT value
export CRYPTO_GATEWAY_PUBLIC_CALLBACK_URL=... # tunnel BASE url, no path
./run_docker.sh
```

`run_docker.sh` forwards them with `docker compose exec -e NAME` (no `=value`),
so the values pass from your shell to the container without appearing in the
compose file, an image layer, or any file on disk.

Verify a key is a SANDBOX key before using it:

```
curl -H "x-api-key: $NOWPAYMENTS_SANDBOX_API_KEY" \
     https://api-sandbox.nowpayments.io/v1/currencies
```

200 means sandbox. **403 `INVALID_API_KEY` while the same key works against
`api.nowpayments.io` means it is a LIVE key.** Do not substitute it: the live
API has no `case` parameter, so the round trip cannot do its job there, and
creating payments against it spends real money.

All three variables set runs the round trip. None set skips it loudly and the
verdict says so. **Some** set is a failure, not a skip -- a half-configured run
is a typo to surface, not a choice to respect.
