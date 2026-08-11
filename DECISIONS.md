# Design decisions

Why this add-on is built the way it is. Each entry records the decision, what
forced it, and what was rejected — because the rejected option is usually the
obvious one, and without the reason someone will "simplify" back to it.

Entries are append-only. If a decision is reversed, add a new entry saying so
rather than editing the old one; the fact that we once believed something is
part of the record.

---

## 1. Everything ships under `addons/Community/crypto_gateway/`

**Decision.** Zero core files modified or overlaid. New files in core
*directories* are acceptable where ASTPP provides one as an extension point
(`application/config/addons/<name>/`); overlaying an existing core file is not.

**Why.** The installer copies add-on files over the app root and records the
paths for deletion on uninstall. An add-on that overlays a core file therefore
*deletes that core file* when uninstalled — and after an ASTPP upgrade, deletes
the newer version. This is a data-loss bug, not a style preference.

**Consequence we accepted.** The add-on cannot add itself to the admin menu:
the main navigation lives in a core view, and editing it would be an overlay.
The settings page is reachable by URL. See entry 12.

---

## 2. Idempotency is `INSERT IGNORE` + `affected_rows()`, not try/catch

**Decision.** The credit gate is a unique-constrained insert whose success is
read from `affected_rows()`, inside an explicit transaction, with a confirming
`SELECT` on the zero-row branch.

**Why.** CodeIgniter 2.1 never throws on a failed query
(`system/database/DB_driver.php:301-336`). It has two modes: `db_debug TRUE`
echoes an HTML error page and calls `exit()`; `db_debug FALSE` returns `FALSE`
and carries on. A `try/catch` around `$this->db->insert()` is dead code, and
under `db_debug FALSE` a duplicate-key insert would fall straight through into
the credit call and double-credit.

`INSERT IGNORE` downgrades a duplicate key to a warning, so no error path is
taken at all and the value of `db_debug` cannot change the outcome. Uniqueness
is enforced by InnoDB via `crypto_credit_ledger.uq_credit_once` — there is no
check-then-act window because there is no check.

**Rejected.** `trans_begin()`/`trans_commit()`: `trans_commit()` commits
unconditionally and only `trans_complete()` consults `_trans_status`
(`DB_driver.php:537-551`), so it would happily commit a transaction in which a
query had already failed. We use `trans_begin()` and check `trans_status()`
ourselves.

**Subtlety.** `INSERT IGNORE` also downgrades *non-duplicate* errors
(truncation, NOT NULL, bad datatype) to warnings, which would look identical to
"already credited" and silently skip a legitimate credit. The confirming
`SELECT` on the zero-row branch distinguishes them: row present means a real
duplicate, row absent means something else failed and we must not credit.

---

## 3. A named lock serialises all crypto credits

**Decision.** `GET_LOCK('astpp_crypto_credit')` around the credit path.

**Why.** ASTPP picks invoice numbers with an unlocked `MAX+1`
read-modify-write (`libraries/astpp/invoice.php:53-93`) and there is no unique
key on `invoices.number`. Two concurrent credits to *different* accounts can
therefore collide on the invoice number; a per-account row lock does not cover
it. Top-ups are low frequency, so serialising them costs nothing.

**Known limit.** This does not fix the same race against a simultaneous admin
manual recharge. That is pre-existing core behaviour and out of scope.

---

## 4. The webhook response is a constant

**Decision.** Every request to the webhook returns byte-identical output:
`200`, four fixed headers, empty body. Good signature, forged signature, absent
signature, unknown sub-path, unknown payment, rate-limited flood, internal
exception — all identical.

**Why.** An attacker holding a candidate secret must learn nothing by sending
it. A correct guess has to look exactly like a wrong one.

**Mechanism.** `_remap()` rather than named methods: CodeIgniter answers a call
to a missing method with `show_404()`, which emits a styled HTML page under a
404 status — instantly distinguishable from a real delivery.

**Consequences accepted.**

- A rate-limited delivery is answered `200`, so the processor treats it as
  accepted and stops retrying. Returning `429` would leak the limiter's
  existence and let an attacker map the threshold.
- We can never tell a processor to retry.

Both are recoverable only by reconciliation, which makes the reconciler
(**slice 7**) a hard dependency of this decision, not an enhancement. A webhook
body is only a signal that something changed; authoritative state always comes
from `fetch_state()`.

---

## 5. `output_buffering` is a deployment requirement, with a mitigation

**Decision.** Require `output_buffering` in php.ini, ship an early output
buffer as mitigation, and check both at runtime on the settings page.

**Why.** ASTPP's bootstrap emits stray bytes before any controller exists —
`application/hooks/router.php` ends with a newline *after* its closing tag, and
several `application/config` files do the same. With buffering off those bytes
flush immediately, which commits PHP's default headers, so the webhook
controller finds `headers_sent()` already true and cannot set its own. The
endpoint then answers with `Content-type: text/html` and a whitespace body, and
its responses are constant only by accident.

These are core files. The add-on cannot fix them at source and must not overlay
them (entry 1).

**How the mitigation was chosen.** ASTPP scans
`application/config/addons/<name>/` for `constants.php`, `hooks.php` and
`routes.php`. Measured bootstrap order:

```
CodeIgniter.php:65   require config/constants.php   <-- our buffer starts here
CodeIgniter.php:125  load_class('Hooks')            -- includes config/hooks.php
CodeIgniter.php:132  _call_hook('pre_system')       -- includes hooks/router.php
CodeIgniter.php:139  load_class('Config')           -- includes config/config.php
```

A `pre_system` hook runs at 132 and so **cannot** catch the trailing whitespace
of `config/hooks.php`, emitted at 125. `constants.php` runs at 65, ahead of
every known source. Nothing before line 65 emits anything: `index.php`,
`system/core/Common.php` and the first 112 lines of `config/constants.php` all
open with `<?php` and never close.

**Measured**, not reasoned: with `output_buffering=0`, body `3 bytes → 0` and
`Content-Type: text/html → text/plain`.

**Why it is still a mitigation and not a fix.** Anything emitting before
CodeIgniter bootstraps — an `auto_prepend_file`, an editor-added BOM, a startup
warning with `display_errors` on — defeats it. And ASTPP locates the file via
`getcwd()`, so an unusual working directory means it never loads at all, with
no symptom.

That last hole is why the file defines `CRYPTO_GATEWAY_EARLY_BUFFER`
unconditionally and the settings page checks **two independent facts**. Checking
only the ini setting would report a deployment healthy while its mitigation had
silently stopped loading.

**Scope.** The buffer is confined to the webhook path. Buffering all of ASTPP
would change behaviour far beyond this add-on — it streams CSV exports and PDF
invoices. The 4096-byte chunk size mirrors `output_buffering = 4096` exactly.

---

## 6. The rate limiter uses the filesystem, not the database

**Decision.** File-per-key fixed-window counters under
`sys_get_temp_dir()/astpp_crypto_ratelimit`, checked before the add-on opens a
database connection.

**Why.** The endpoint is unauthenticated. A limiter that reads a table has
already paid the cost it exists to avoid: it turns one anonymous packet into one
query, which is precisely the amplification an attacker wants.

**Fixed window, not sliding.** A sliding window needs the timestamp of every
hit — unbounded memory per key under exactly the flood this is meant to survive.
The cost is a boundary burst of up to 2× the limit, acceptable because this
stops floods rather than metering a paid API.

**Atomicity.** `fopen('c+')` then `flock(LOCK_EX)` around the whole
read-modify-write. Proven by test, not asserted: 60 concurrent processes against
one counter with a cap of 20 allow exactly 20.

**Fails open.** If the directory or lock is unavailable, requests are allowed.
The signature is the security boundary; the limiter is cost control. Failing
closed would turn a full disk into "no customer can ever be credited again".

**Known limits.** Counters are local files, so N app servers behind a load
balancer each get their own budget (effective limit N×). `flock` is advisory and
unreliable on NFS.

**Configured from the environment, not the database** — reading its own limits
from a table would mean a query before the limit is applied.

**Keyed on `REMOTE_ADDR` only.** `X-Forwarded-For` is attacker-controlled on an
endpoint with nothing authenticating in front of it; keying on it would let one
source spend everyone else's budget while evading its own.

---

## 7. The webhook body is authenticated, never authoritative

**Decision.** The account to credit and the amount come from the
`crypto_payment` row, found by the processor's reference. No code path reads an
account or amount from the callback body.

**Why.** A signed body still only *describes* a payment; it does not get to
nominate whose balance moves. That binding was fixed when the charge was opened.

Paymento's callback carries no amount at all, which confirms the shape is right
rather than merely convenient.

---

## 8. Deliveries are recorded before they are authenticated

**Decision.** `crypto_webhook_event` is written after the rate limiter and
**before** signature verification.

**Why.** The first callback from a new processor is the one most likely to fail
verification — Paymento's documentation gives three different spellings of the
signature header, so the real name has to be read off a real delivery. If
capture happened after verification, that first delivery would be discarded
unrecorded and the on-chain payment that produced it would be spent for nothing.

It sits *after* the limiter for the same reason every other lookup does: an
unauthenticated request must not be able to compel unbounded writes.

**Stored byte-exact** in a `MEDIUMBLOB`. The signature is computed over those
bytes, so a charset conversion would make the stored copy useless for
reproducing a verification failure — the main thing anyone will ever want it
for. Every header is stored, not a chosen few, via
`JSON_INVALID_UTF8_SUBSTITUTE`: without that flag, attacker-controlled
non-UTF-8 header bytes make `json_encode` return `false` and the headers are
lost.

---

## 9. Adapters are written to the disagreements, not to any one source

**Decision.** Where a processor's own sources contradict each other, hedge
across all of them rather than picking one.

**Paymento, speed field — four spellings.** Docs say `Speed`, the OpenAPI spec
says `riskSpeed`, WooCommerce and WHMCS send `speed`, OpenCart sends `Speed`.
`0` accepts mempool; `1` waits for confirmations. A wrong spelling means the
field is ignored and it falls back to `0` — a double-spend hole that is
indistinguishable from success until someone exploits it. **All three spellings
are sent, all set to 1.**

**Paymento, signature header — three spellings on one page.**
`X-HMAC-SHA256-SIGNATURE`, `X-Hmac-Sha256-Signature`, and — in the curl example
— `HMAC_SHA256_SIGNATURE`, with no `X-` prefix and underscores. The third is not
a case variant. All three official plugins hedge differently, which says they
all hit it. We canonicalise: lowercase, `_`→`-`, optional `x-` prefix.

**Signature case.** Docs and two plugins say uppercase hex; WooCommerce
lowercases both sides. We normalise both sides then `hash_equals`. Hex is a
case-insensitive encoding, so accepting either case forges nothing — a forger
still has to produce the correct digits.

**Never `==`.** Paymento's own sample uses `==`; NOWPayments' PHP sample uses
`==`; OxaPay's uses `===`. All three are wrong. `hash_equals` always.

---

## 10. Two documented gaps are left as gaps

**Decision.** Paymento order status `6` and the `Revert` status both map to
`UNKNOWN` — not creditable, and *not* treated as a reversal either.

**Why.** The OpenAPI enum is explicitly `[0..9]`, so `6` exists, but the docs
skip from `UserCanceled (5)` to `Paid (7)`. Separately, `Revert` is named in the
docs with no numeric value. Circumstantially `6` is probably `Revert` — it is
the one name without a number and the one number without a name.

Guessing wrong in either direction is worse than admitting we do not know:
treating `6` as `Revert` would flag good payments for reversal; treating it as
confirmed would credit a reverted one. `crypto_webhook_event` records every
delivery, so the answer arrives with the first real payload.

---

## 11. Confirmation basis — the interface was wrong, and the second adapter proved it

**Decision.** An adapter declares what its "confirmed" rests on:
`BASIS_CHAIN_EVIDENCE` (per-transaction counts we verify ourselves) or
`BASIS_PROCESSOR_ATTESTATION` (the processor asserts it and supplies no numbers).
The deployment decides which it will credit on.

**What forced it.** The original rule demanded per-transaction confirmation
counts from every processor. That was a *Paymento-specific paranoia generalised
into a universal rule*: Paymento's `Speed` field may be silently ignored, so
their word alone is not good enough. NOWPayments never accepts mempool and
publishes **no** per-transaction data at all — no array, no counts, no hashes.
Under the old rule not one of their payments could ever have been credited, and
the only way to force one through would have been for the adapter to fabricate
evidence.

This is exactly why the second adapter was built before the customer flow.

**Conditions attached.**

- **Strict by default, in code, not merely in configuration.**
  `is_creditable($accepted = null)` falls back to chain-evidence-only when
  passed `null`, an empty array, or a non-array. Accepting a processor's word
  has to be typed out. A guarantee that quietly relaxes itself on someone else's
  deployment is the same failure shape as entry 5.
- **The basis is recorded on every credit, always.** Carried through
  `Crypto_credit`'s existing `extra` passthrough into
  `payment_transaction.transaction_details`, so no change to the credit path and
  no new column. If a processor turns out to have been lying, the credits that
  rested on its word must be identifiable afterwards — and that is impossible to
  reconstruct later, so it is written at the moment of the decision.

**`proven_basis()` checks rather than believes.** An adapter that declares
`CHAIN_EVIDENCE` but supplies no usable transactions gets `NONE` and credits
nothing. Claiming more than you can show buys you less, not more.

**Paymento is unweakened**: it still faces the full count check.

**Attestation is not worthless**, which is why it is offered at all:
NOWPayments' vocabulary separates `confirming` ("detect the funds on the
blockchain") from `confirmed` ("accumulated enough confirmations"). Only the
latter maps forward. What we cannot do is check their arithmetic.

**Known weakness, recorded honestly.** `transaction_details` is a JSON blob, not
a first-class column, so querying "which credits were attested" is a `LIKE`.
A proper column is worth adding when the schema next versions.

---

## 12. The processor name never becomes a file path

**Decision.** `Crypto_processor_factory` resolves adapters through an explicit
allowlist. The configured name is used **only** as an array-key lookup against
literal keys; every filename and class name is a constant written in that file.

**Why.** `crypto_processor` is an admin-editable row in ASTPP's `system` table,
so for this purpose its value is untrusted input — an operator typo, a
compromised admin session, or SQL injection anywhere else in ASTPP could put
arbitrary text there. If that text were interpolated into a filename, the
factory would be a local-file-include primitive.

The guarantee is structural rather than a matter of filtering: there is no
string in that class that both contains a path and touches the caller's value.
Sanitising input would be the weaker guarantee; not using it is the stronger one.

**Also fixed by this.** The previous `switch` lived in `Cryptowebhook`, which
meant adding a processor was an edit to the webhook controller — breaking the
rule the abstraction exists to serve.

---

## 13. Testing conventions

**A slice is done when its test passes**, not when the code looks right.

**Tests must not be able to pass for the wrong reason.** This is not
theoretical: slice 2's "indistinguishable responses" originally passed because
all four responses were equally *uncontrolled* — PHP's default headers and three
bytes of stray whitespace, four times over. It was caught by asserting the body
was empty and the headers were ones we set, not merely that the four matched.

Standing rules that came out of that:

- Assert what the values *are*, not only that they match each other.
- Every "nothing happened" assertion needs a paired positive assertion that
  requires the code to have run. "Balance unchanged" passes trivially if the
  request 404'd.
- Anti-vacuity checks are part of the test, not extra: that the limiter passed
  traffic *up to* the cap, that two canonicalisations genuinely *differ*, that
  a speed field is *present* as well as non-zero.
- Never suppress stderr in a test harness without a reason. A hidden error
  once looked exactly like "the limiter refused all 60 requests".
- **A pipeline reports its LAST stage.** `php probe.php | sed 's/^/  /' || FAIL=1`
  throws away the probe's exit status and reports sed's. This shipped, and a
  section with two failing assertions reported PASS while the suite reported
  ALL SLICES PASS. Capture to a file, check the status, then format.
- A test that cannot run must SKIP LOUDLY and be counted. A suite reporting a
  clean PASS while an entire section silently no-opped is the same lie as an
  assertion that passes for the wrong reason.

**The transport is injectable in every adapter.** Paymento has no sandbox host,
so testing there means real testnet coin against the production API. Canned
payloads exercise every branch of the money logic offline.

**NOWPayments was chosen as the second adapter** over OxaPay on two grounds,
both verified live rather than taken from docs: it has a working sandbox
(`api-sandbox.nowpayments.io` answers, with a `case` parameter that forces
terminal states and drives real IPNs without funds), and it differs from
Paymento on every axis worth testing. OxaPay's advertised sandbox host does not
resolve, it has no documented way to force a terminal state, and it signs the
raw body exactly like Paymento — it would have validated almost nothing.

---

## 14. Not one float touches an amount

**Decision.** `Crypto_quote` is bcmath on decimal strings throughout. No value
in the money path is ever cast to float, and comparisons use `bccomp` rather
than `<`.

**Why.** Two reasons, and the second is the one that bites.

`accounts.balance` is `decimal(20,5)` and on-chain amounts run to 18 decimal
places; neither survives a round trip through a double.

More seriously, **under PHP 7.x casting a float to string is locale-dependent**,
and ASTPP does this to itself: `application/libraries/locale.php:46` calls
`setlocale(LC_ALL, ...)`, and `LC_ALL` includes `LC_NUMERIC`. A German
customer's session turns `12.5` into the string `"12,5"`, which MySQL then reads
as **12**. The bundled TCPDF already defends itself with
`setlocale(LC_NUMERIC, 'C')` at `tcpdf.php:6266` — so this is a live hazard in
this codebase, not a hypothetical.

**Input rule: reject what changes the value, normalise what cannot.** `"12,50"`
is 12.50 to a German and 1250 to bcmath, so it is refused rather than guessed
at. Surrounding whitespace cannot change the meaning of a number and browsers
produce it constantly, so it is trimmed. An earlier version of this file claimed
nothing was ever coerced, which the trimming contradicted; the rule above is
what the code actually does and what it should do.

Settings get the same treatment: a `markup_percent` that has picked up a comma
falls back to 0 rather than being parsed by bcmath as a different number.

---

## 15. The random offset, and why a UNIQUE constraint backs it

**Decision.** Every quote adds a random 1–99 cent offset, and
`crypto_payment.collision_key` carries a UNIQUE constraint over
(processor, currency, quoted amount). The caller re-rolls until the database
accepts one.

**Why the offset.** On account-based chains — Ethereum, Tron, Solana — Paymento
uses ONE static merchant address and matches incoming payments to open invoices
**by amount**; only UTXO chains get a derived address per invoice. Two customers
topping up EUR 500 in USDT therefore produce identical expected amounts and the
processor cannot tell whose money arrived.

**Why a percentage markup does not substitute.** It is deterministic: two
identical requests still produce two identical totals.

**Why the constraint.** With 99 possible values, two open invoices for the same
base amount still collide about 1% of the time. Uniqueness is enforced by InnoDB
rather than by checking first, for the same reason the credit gate is: two
customers submitting at the same instant cannot both pass a check-then-insert.

`random_int`, not `rand`: this value is what stops one customer's payment being
matched to another's invoice, so a predictable sequence would let someone
deliberately collide with a pending top-up. That makes it a security value.

**Note.** `collision_key` is nullable, and NULL does not collide in MySQL. Once
a payment reaches a terminal state its key should be cleared so the amount
becomes reusable. That belongs to settlement and is **not yet implemented**.

---

## 16. The customer flow reads its account from the session only

**Decision.** There is no code path in `Cryptopay` that reads an account
identifier from the request. Not "we validate the submitted id" — there is no
submitted id.

**Why that framing.** A request cannot express whose balance to top up, so no
tampering can redirect a payment and no future edit can weaken a check that does
not exist. The identity is re-read from `accounts` on every request (matching
`application/modules/user/controllers/user.php:41-55`), so a session belonging to
an account since deleted or disabled stops working immediately.

**Prepaid only.** `posttoexternal` must be 0. For a postpaid account a credit
SUBTRACTS from balance (which there means amount owed) and `generate_invoice()`
is skipped entirely (`libraries/astpp/invoice.php:158-162`). `Crypto_credit`
already refuses these; refusing in the flow too means a customer never reaches a
payment page for a payment we would not credit.

**Ordering: record, then charge.** The `crypto_payment` row is written before the
processor is contacted. A failed charge leaves an unused OPEN row, which is
harmless and reconcilable. The other order risks a customer paying against a
charge we have no record of, which is unrecoverable without manual work.

**The return URL proves nothing.** It is a browser redirect the customer
controls, so the landing page never claims a payment succeeded. Balance moves on
the authenticated callback and nowhere else.

**§4.7 answered:** ASTPP ships no recharge minimum or maximum. The only related
setting in the schema is `products_topuplist`, which is a product list rather
than a limit. Nothing to inherit; the floor is ours, defaulting to 5.

---

## 17. What the live sandbox found that offline tests could not

**Ran for real:** NOWPayments sandbox, three scripted cases, genuine signed IPNs
delivered over a public tunnel. All three now behave correctly -- `success`
credits exactly once and is recorded as `PROCESSOR_ATTESTATION`,
`partially_paid` and `failed` credit nothing.

Getting there exposed four things, and every one of them was invisible to the
offline suite.

**1. `case` was on the wrong endpoint.** `POST /v1/invoice` answers
`400 INVALID_REQUEST_PARAMS: "case is not allowed"`. It belongs on
`/v1/payment` and `/v1/invoice-payment` -- an invoice is only an offer, and the
scripted lifecycle belongs to the payment made against it. Removed from
`create_charge` entirely: the production path has no business being able to
request a faked settlement.

Every offline test passed with `case` on that call, because **a canned
transport accepts any payload you hand it**. That is the boundary of what
injected-transport testing can tell you.

**2. There was no way to configure sandbox mode.** The factory never passed a
`sandbox` flag, so the webhook adapter called `fetch_state` against the LIVE API
holding a sandbox key and got `403 INVALID_API_KEY` on every delivery. The
exception was swallowed into the constant 200 -- correct for the endpoint, and
the reason the failure was silent. Added `crypto_sandbox`.

**3. Two of the three cases were passing vacuously, and the audit missed them.**
`partially_paid` and `failed` assert *nothing was credited*. Nothing was
credited because, thanks to (2), nothing was ever **evaluated**. Both would have
passed against a completely broken adapter.

The audit did not catch this because the audit examined the offline suite, and
these assertions only existed in the live one. **Auditing tests you can run is
not the same as auditing all your tests.**

Fixed with a paired positive: every case now asserts the delivery *reached a
verdict* rather than sitting at the `received` outcome written at capture.

**4. The signature-header heuristic matched `sign`, not `sig`.** NOWPayments
sends `x-nowpayments-sig`, so `crypto_webhook_event.signature_header_name` was
NULL on deliveries the adapter had just verified -- and the stored row could not
be used to reproduce the verification, which is the main thing that table is
for. Now `/sig|hmac|hash|digest/i`.

**Diagnostic note.** Including the response body in HTTP errors -- added one
step earlier for exactly this reason -- turned (2) into a one-line diagnosis.
`http_status_403` alone says nothing; `INVALID_API_KEY` says everything.

**Environment note.** `php:7.4-cli` has no `procps`, so `pkill` is unavailable
in the test image. Kill stray servers by scanning `/proc`.

---

## 18. Canonicalisation: moot, not answered

**Decision.** Keep `sort_mode = both`. Do NOT pin it.

**What the real delivery showed.** NOWPayments sends the callback body **already
deep-sorted** -- top level and the nested `fee` object alike. So raw bytes,
shallow `ksort`, deep sort, escaped slashes and unescaped slashes all produce
byte-identical payloads, and all five reproduce the real signature.

**Why that is not an answer.** The payload cannot discriminate between the two
canonicalisations, because on this input they are the same operation. Their Node
sample deep-sorts and their PHP sample `ksort`s once; that disagreement is still
unresolved, and pinning either would be betting on a distinction no observed
delivery has tested.

The evidence changes the risk, not the question: if a delivery ever arrives
unsorted, that is the payload that decides it. Accepting both remains correct
until then.

---

## 19. The settlement rule: credit what settled, once, when terminal

**Decision.** The core asks every adapter exactly two questions -- is this
payment TERMINAL, and what SETTLED fiat AMOUNT landed -- and the rule is one
line: credit what settled, once, when terminal. Amount credited is
`min(settled, requested)`; the excess of an overpayment is recorded, never
refunded; a shortfall simply credits less. Terminal payments that credit
nothing are closed (`CLOSED_UNPAID`) and release their collision key, as do
credited ones -- closing the open item from entry 15.

**Deleted: the tolerance band and pro-rata design** planned in REQUIREMENTS
§4.4. Underpayment tolerance is a setting in each processor's dashboard
(NOWPayments: "payment covering", 0-10%), applied by THEM before they report.
Ours to document, not compute. Underpayment stopped being a special case the
moment the settled amount became the thing we credit.

**Zero processor status strings outside adapters** (verified by grep). Each
adapter declares, in its own file: which of its statuses are terminal, which
field carries settled fiat, which statuses credit nothing regardless.

**What re-deriving NOWPayments from their docs found -- both suspicions
confirmed:**

1. **We were crediting on statuses their docs say not to grant on.**
   `confirmed` means confirmed ON CHAIN, `sending` means in transit to the
   merchant -- "only finished: the funds have reached your personal address"
   is the green light, and a payment can pass confirmed/sending and still land
   `partially_paid`. Both now map to AWAITING_CONFIRMATION, non-terminal.

2. **The amount field we read was the wrong one -- and so was the "right"
   one.** `actually_paid` is crypto, not fiat. The plausible fix,
   `actually_paid_at_fiat`, is UNDOCUMENTED -- no definition anywhere, and 0
   in NOWPayments' own canonical finished-payment example. The documented
   received figures (`outcome_amount`/`outcome_currency`) are crypto, net of
   their fees, possibly in a different coin than the invoice. There is no
   settled-fiat field in this API. So: on `finished`, settled = the invoice's
   own `price_amount` (their tolerance verdict is the status itself); on
   `partially_paid`, settled is honestly NULL -- funds landed, fiat value
   unstated -- and NULL credits nothing. Recovery for partials is
   merchant-driven in THEIR dashboard, whose mark-finished button fires a
   fresh IPN we then credit on.

`partially_paid` is terminal per their docs ("a completed payment ... you've
already received your funds") with no documented automatic transition out.

**Paymento under the same rule:** terminal = Approve, Reject, Timeout,
UserCanceled, Revert; settled = `requestedFiatAmount` on Approve only (Approve
IS their tolerance verdict), 0 on the other terminal states; PartialPaid stays
non-terminal because their flow keeps monitoring it. Chain evidence still
gates Approve exactly as before.

---

## 20. "Partial" is terminal for NOWPayments and non-terminal for Paymento -- both correct

**Do not unify these.** The same word names opposite facts, because it
describes each processor's machinery, not a shared concept.

**NOWPayments `partially_paid` is TERMINAL.** Their words: "a completed
payment. This status means you've already received your funds, but the amount
sent by your customer was less than the settled price." No automatic
transition out of it is documented. Movement afterwards is merchant-driven --
a manual mark-finished button in their dashboard, or a top-up payment created
against the purchase_id -- and either arrives as a FRESH report we then act
on. The payment, as delivered, is over.

**Paymento `PartialPaid` is NOT terminal.** Their flow keeps monitoring an
underpaid order: the customer can complete it, and the order later resolves to
Approve or Timeout. It is a waypoint, not an outcome.

An adapter unifying them would either close Paymento orders that were still
collecting money, or hold NOWPayments partials open forever waiting for a
transition their docs do not define. The interface asks "is this payment done
EVOLVING?" and the honest answer differs per processor. That is the question
working, not a wart.

---

## 21. Identity is the creation-time reference; a second settlement is not a replay

**Decision (user).** `processor_ref` is the CREATION-TIME identifier -- for
NOWPayments the invoice id, verified present in a real captured IPN
(`"invoice_id":4898628330` alongside `"payment_id":5307366508`). One top-up
request gets at most one credit regardless of how many payment attempts the
customer starts under it. Payment-level ids travel as `fetch_ref`: they drive
the server-to-server fetch (NOWPayments' GET keys on the payment id, which
does not exist until a coin is chosen -- the invoice id 404s there, measured)
and are recorded as `crypto_payment.settled_ref` at credit time. They are
never the idempotency key.

**The case this creates.** An abandoned first attempt landing late after a
second attempt credited hits the ledger gate as ALREADY_CREDITED -- correct
for a replay, wrong here: money received, nothing credited. The webhook now
distinguishes them by settled_ref: the SAME settlement redelivered is absorbed
silently; a DIFFERENT creditable settlement under a credited reference sets
`review_reason = second_settlement:<ref>`, records the event outcome, and
logs loudly. The HTTP response stays constant either way -- the flag is for
us, not for the caller.

---

## 22. The reconciler credits through the webhook's own code, or not at all

**Decision.** `Crypto_settlement` is the single implementation of "credit what
settled, once, when terminal", extracted from the webhook the moment a second
caller existed. The reconciler contains no crediting code -- asserted by test,
by grep, on every run. Two places to implement idempotency is one place too
many.

**Failure discipline, each property tested:**
- Overlapping runs: a zero-timeout named lock (`astpp_crypto_reconcile`) makes
  the second run leave as busy. The lock bounds wasted work; it is NOT what
  protects the money -- the ledger's UNIQUE constraint inside the shared
  settlement is, so even lock-less overlap cannot double-credit.
- Webhook mid-reconcile: the same race as two webhooks, decided by the same
  gate. Tested as a reconciler run against a five-webhook burst on one
  payment: one ledger row, one invoice, one balance move.
- Down processor: sweep bounded by `crypto_reconcile_batch` (25), rows rotate
  least-recently-tried first, three consecutive transport errors abort the
  run. A dead processor costs three calls, not one per open row.
- Quote expiry (`crypto_quote_lifetime`, default 2880 min): marks OPEN rows
  EXPIRED and releases their collision key. **The default is deliberately
  LONGER than the processors' own payment windows** -- releasing an amount
  while the old invoice is still payable at the processor would let a new
  invoice receive the old one's money on chains that match by amount. Expiry
  is bookkeeping, not knowledge: the row survives, recent EXPIRED rows stay in
  the sweep, and an expired-then-late settlement still credits.

**Known limit, recorded honestly.** For NOWPayments rows that never received
a first callback, the reconciler holds only the invoice id, and their fetch
endpoint keys on the payment id -- the fetch 404s, lands in the bounded error
path, and recovery waits for an IPN. Full recovery needs a lookup by invoice
(their list endpoint filters on invoiceId); open item.

---

## 23. Surfaces match ASTPP idiom exactly, or the ACL and the templates reject them

**Decision.** The customer and admin screens copy stock ASTPP controllers,
views and menu SQL 1:1. Two failures during slice 6 proved this is a
correctness requirement, not aesthetics -- both produced a broken feature that
every prior slice passed straight over, because no slice before 6 logged in
over HTTP.

**Blank pages from a missing `end_extend()`.** The topup, done and settings
views had `startblock(content)`/`endblock()` but no `end_extend()`. Without
it the template_inheritance helper never renders the parent, so the page is
empty -- a customer reaching the top-up form, or an admin opening settings,
would have seen nothing. Every stock view ends with `end_extend()`; ours now do.

**Action methods must share a permitted menu prefix.** ASTPP's
`check_permissions()` (libraries/astpp/form.php:46) redirects any request whose
URL segment [1], split on `_`, is not in `permited_modules` -- a list built
from each menu URL's second segment (permission.php:76). `crypto_gateway/cancel`
gave `cancel`, absent from the list, so customers were bounced to `user/user`
before the method ran. Stock ASTPP names actions `refill_coupon_add`,
`refill_coupon_delete` -- sharing the list page's prefix. Ours are now
`pending_resume`, `pending_cancel`, `payments_review`, matching the `pending`
and `payments` menu entries. This is the checklist's "match the idiom exactly"
made concrete.

**Menu labels are globally unique per userlevel.** permission.php:59 dedups the
visible menu by `menu_label` alone, lowest priority wins, silently. Our four
labels are asserted unique within each userlevel that sees them, and never
`Configuration` or empty (both dropped unconditionally). Menus are session-
cached, so new items appear only after re-login -- documented in INSTALL_NOTES.md
so it is not mistaken for a broken install.

**Abandoned checkout, cap, cancel.** `crypto_payment.redirect_url` stores the
processor page so a closed tab can resume the same quote. At most 3 OPEN
top-ups per account (each holds a unique amount). Cancel releases the collision
key exactly as expiry does, so the cap never traps a customer for 48h.

**History is free.** Verified, not assumed: the credit chain's
product_category=3 / charge_type=REFILL row reaches user_refill_report, the
admin refill report, and the prepaid PDF invoice with no extra code.

**Review queue.** The admin payments grid doubles as the review queue: the
second-settlement flag (slice 2) and EXPIRED rows (slice 7) surface via its
default filters, and mark-reviewed records who and when while keeping the
reason. Detection built in earlier slices now reaches a screen.

---

## 24. Paymento is DROPPED -- kept only as the interface proof, not for production

**Decision (user).** No Paymento testnet payment, no IPN registration, no
further work. The adapter stays in the repo for one reason: it is the second
independent implementation that proved the processor interface holds (four
spellings of one field, three of one header, a raw-body signature scheme
opposite to NOWPayments' re-serialised one). That job is done.

**Status: UNTESTED AGAINST A LIVE ENDPOINT. NOT FOR PRODUCTION USE.** Paymento
has no sandbox host, so every Paymento assertion in this repo is offline against
canned payloads. The four documented gaps -- order status 6, `Revert`'s missing
number, the real signature header name, the actually-sent speed field -- are
pinned by hedging, never confirmed by a real callback. `create_charge`,
`fetch_state` and `verify_callback` have never exchanged bytes with Paymento.

Anyone enabling `crypto_processor = paymento` on a live system is running
unverified code on a money path. Do not, without first: registering the IPN URL
(`POST /v1/payment/settings`), capturing a real callback to confirm the header
name and status enum, and a testnet payment on an account-based chain (TRON, not
BTC) to answer the wallet-connect question. Until then it is reference code.

---

## 25. Controller and model FILES are lowercase (case-sensitivity)

**Decision.** Controller files are lowercase (`cryptowebhook.php`), model files
are lowercase (`crypto_gateway_model.php`); the CLASSES inside stay Ucfirst
(`class Cryptowebhook`). Library files stay Ucfirst.

**Why, and how it was nearly shipped broken.** MX's router
(third_party/MX/Router.php:92) resolves a controller by `is_file( .
 . )` using the RAW lowercase URL segment -- it looks for
`cryptowebhook.php`, never `Cryptowebhook.php`. `Modules::find` resolves models
the same way (lowercase), but tries `ucfirst` FIRST for libraries -- which is
why libraries are Ucfirst and everything else is lowercase. ASTPP's own tree
follows exactly this: lowercase `systems.php`, `system_model.php`, Ucfirst
`common.php` in libraries/astpp.

Every slice test until the clean-room ran against a bind-mount on a Windows
host, whose filesystem is CASE-INSENSITIVE, so `Cryptowebhook.php` matched a
lookup for `cryptowebhook.php` and everything passed. The add-on would have
404ed every route on any real Linux server. The clean-room install -- files
copied by the real installer onto the container's case-sensitive ext4 -- is
the only test that exercised a case-sensitive filesystem, and it caught this
immediately: every `crypto_gateway/*` route 404ed until the files were renamed.

This is the single most important thing the clean-room proof found, and it
would not have surfaced any other way.

---

## 26. Clean-room install proof

**Decision.** `run_clean_install.sh` + `docker-compose.clean.yml` install the
packaged add-on the way an operator does and run the money path against it.

**What "the way an operator does" means, corrected.** ASTPP has NO upload UI
(scouted: the addons module has no file-upload handler). An operator places the
folder on disk (git/scp) and clicks Install, which is a GET to
`addons/addons_install/<type>/<tech_name>/install/<new>/<old>`. The installer
shells out `/bin/cp -rf .../web_interface/astpp/. <FCPATH>` and runs the install
SQL by `explode(';')` + `array_pop` inside a transaction.

The clean-room starts from a base-schema-only database and an app copy that does
NOT contain the module, sets the admin password the way the app encodes it,
logs in over HTTP, and triggers the real installer. It verifies the files were
copied, the tables/settings/menu/cron/template created, and the addons-table row
written with the version and file manifest -- then runs slices 1, 2 and 7
against the result. This is the only test that exercises the real installer and
a case-sensitive filesystem; it found the case bug (entry 25) and the
HTML-entity-semicolon split hazard in the email template.

**Packaging notes captured here so they are not rediscovered:** the install SQL
must end its last statement with `;` then a newline (the installer `array_pop`s
the final fragment); no `;` may appear inside a string literal (an `&raquo;`
HTML entity in the email template split a statement mid-string and had to be
removed); version components must be single-digit (the installer strips dots and
reassembles with a dot between every digit); the folder name must equal
`module.xml` `tech_name`.

---

## 27. Slice 10: routes resolve, and pages actually render (and two bugs it caught)

**Why this slice exists.** Every slice before it exercised controller *classes*
directly. Nothing ever asked the router to resolve an installed URL, and nothing
ever rendered a page through a real HTTP request with a real session. The first
live install surfaced exactly the two failures that gap allows: a settings page
that rendered with the wrong chrome, and confusion over whether an admin hitting
a customer URL was broken or by-design. A class-level suite is structurally
blind to both.

**Part 1 -- route resolution (`route_resolve_probe.php`).** Reads the install
SQL, extracts every `menu_modules` and `cron_settings` URL, and resolves each
one the way `MX_Router::locate()` does (sub-controller file, else module-default
controller), asserting the controller FILE exists at the exact case used and the
resolved method is public and routable. It runs on the Linux image, so
`is_file()` is case-sensitive -- a menu row pointing at a mis-cased controller
(the entry-25 bug) fails here. Driven by the SQL, so a new menu/cron row without
a matching controller+method fails without anyone updating a list. Paired
negatives prove the resolver can say no: a mis-cased module and a phantom method
must both fail to resolve.

**Part 2 -- render matrix (`run_render.sh`).** Starts `php -S`, logs in a real
admin and a real customer over HTTP (password set to a known value by
reproducing ASTPP's deterministic BF-ECB `encode()` from the same conf the app
reads), and fetches each page. Every assertion is paired: a 200 page must
contain the marker it is supposed to render AND must not contain a marker that
would only appear on the wrong page or an error page, so a blank or errored
response cannot pass. Role boundaries are checked both ways -- customer pages
bounce an admin, admin pages bounce a customer.

**Bug 1 the render test caught: the settings sidebar guard was the wrong marker.**
The fix for the reported "mixed into the configuration page" symptom was to stop
`view_crypto_settings.php` double-extending `left_panel_setting_master.php` (it
now extends `master.php` only, like the grid pages). The regression guard I first
wrote -- "page must not contain `systems/configuration/`" -- failed, because the
standard admin nav carries one `systems/configuration/global` link on *every*
admin page, the correct pages included. The real signature of the wrongly-grafted
sidebar is the `<ul class='sidemenu'>` that only `left_panel_setting_master`
emits. The guard now keys on `class='sidemenu'`; empirically both the settings
page and the known-good payments page carry zero of them.

**Bug 2 the render test caught: two admin-only / customer-only holes.**
- `cryptosettings` held processor secrets and the attestation switch behind only
  a `user_login` check -- any logged-in *customer* could read the health panel
  and POST `save` to rotate secrets. Fixed by loading `astpp/form` in its
  constructor, exactly as the core settings controller does
  (`systems.php:34`): its `check_permissions()` admits only sessions whose
  `permited_modules` lists this page, and the installer grants the cryptosettings
  menu to userlevels -1 and 2 only. No bespoke role check to drift.
- `cryptopay` (the top-up entry) had no role guard, so an admin who typed the URL
  got the top-up form, and `create()` would open a charge crediting the admin's
  own account. Added the same customer-only guard the pending list uses
  (logintype 0 or 3), with a legible flash message on the bounce.

**On the pending admin-bounce being "silent."** An admin hitting
`crypto_gateway/pending` is stopped by ASTPP's own module ACL
(`form.php` `check_permissions`, loaded by that controller for the grid helpers)
*before* our `_customer_only()` runs, and redirected to the dashboard. That is
graceful -- not a 404, blank, or crash -- and confirms the page is customer-only
by design. The redirect shows no message only because core sets its deny notice
with `set_userdata()` while the template reads `flashdata()`; that mismatch is in
core, which this add-on does not modify. `cryptopay`, which loads no `astpp/form`,
reaches our own guard and so bounces *with* a message.

---

## 28. Access-control review: the who-can-reach-what pass, and its rule

**Why.** Slice 10 caught two access-control holes (a customer-reachable secrets
page, a guardless top-up). Two holes of one kind means the kind was never
tested: ten slices, a security pass and an audit all checked LOGIC, none logged
in as the wrong role and tried a URL. So a focused pass did exactly that -- every
controller and public method, as anonymous / customer(0) / provider(3) /
reseller(1) / sub-admin(2) / super-admin(-1), proved with a real HTTP request per
role per endpoint (`tests/run_access_review.sh`, slice 11).

**The rule it established (F1).** NEVER trust ASTPP's menu ACL for the who-check.
`libraries/astpp/permission.php:75` uses assignment (`$sub_main_module=`) where it
means comparison, so for a reseller the grant test is always true, and a reseller
reaches any module whose menu id sits in its (dangling, over-provisioned) seed
permission list. On a stock schema our four menus land at ids 567-570, and
userlevel 1 already lists 568 and 570 -- so a reseller reached the pending list
and, worse, `cryptosettings` (processor secrets + the attestation switch). The
ACL is fail-open, on every install. **Every controller now states its own
positive role requirement and trusts nothing else.**

**What was found and changed:**

- **F1 (high) -- reseller reached the secrets page.** `cryptosettings` now checks
  `userlevel_logintype === '-1'` positively and no longer loads `astpp/form`
  (so it does not even run the buggy ACL). Super-admin only.
- **`_admin_only()` under-checked.** It bounced only customers/providers, so a
  reseller who passed the ACL would have reached the payments grid and the review
  action. Rewritten as a positive super-admin check.
- **F2 -- the userlevel-2 grant was inert.** The installer granted the admin
  menus to userlevels -1 AND 2, but ASTPP gates sub-admins through the per-account
  permissions JSON, which the add-on never populated -- so sub-admins were bounced
  anyway. The misleading grant is removed; admin pages are super-admin only until
  sub-admin support is a deliberate, wired-up decision.
- **F3 -- four guardless methods.** `pending_search`, `pending_clearsearchfilter`,
  `payments_search`, `payments_clearsearchfilter` relied on the constructor ACL
  alone; a reseller reached one. Each now calls `_customer_only()` /
  `_admin_only()`. (Blast radius had been small -- they mutate only the caller's
  own session search state -- but it was the same category.)
- **F4 -- the reconciler was unauthenticated.** "Every ASTPP cron endpoint is
  unauthenticated" describes the platform's weakness, not a justification: an
  anonymous caller could drive up to `crypto_reconcile_batch` outbound processor
  API calls per hit and read the sweep counts. The installer now generates a
  64-hex shared secret, stores it hidden (`is_display=1`, `crypto_secrets` group,
  not user-editable), and embeds it in the cron URL; over HTTP `run()` requires it
  via `hash_equals()` and 404s otherwise. CLI is exempt -- a shell already owns
  the box, which is how the slice tests invoke it.
- **F5 -- the harness shipped.** `cryptoharness` (setpassword/setbalance/credit on
  any account) is HTTP-inert via its SAPI guard, but a money-moving test
  controller has no business in a production docroot. It is now stripped from the
  release tarball entirely, kept only in the dev tree for CLI slice tests.
- **F6 -- the dev tree shipped and was partially fetchable.** Fixed at the source,
  not with an .htaccess patch: `tests/build_release.sh` assembles a tarball
  containing ONLY what ships (module.xml, database/, static/, web_interface/ minus
  the harness, operator docs) and asserts the harness, `tests/`, docker config
  (dev keys), and internal docs are absent, and that every shipped `.php` is
  BASEPATH-guarded or a view. That tarball is the supported install artifact.

**Clean, and proven so:** IDOR -- `pending_resume`/`pending_cancel` are scoped to
the session account (model filters on `accountid`); with two real customers, 9001
cannot touch 9002's top-up. The webhook exposes only `_remap`, signature-gated.
No hardcoded real secrets, no `.DS_Store`/junk in the tree.

**Slice 11 is the standing gate:** a status matrix plus positive/negative
assertions for every role x surface, the reconcile-secret behaviour, harness
inertness and the IDOR pair, with the canary wired in.

---

## 29. module_permissions is a leaky CSV -- clean up on uninstall, grant defensively on install

**The ASTPP design flaw.** A userlevel's menu grants live in
`userlevels.module_permissions` as a comma-separated string of `menu_modules`
ids. ASTPP never garbage-collects it: uninstalling an add-on deletes its
`menu_modules` rows but leaves their ids behind in every userlevel that had
them, now pointing at nothing. `menu_modules.id` is AUTO_INCREMENT, so the next
add-on's rows take fresh ids -- and sooner or later a fresh id equals one of the
orphans a userlevel still carries. That userlevel silently "has" the new menu it
was never granted. This is precisely the F1 mechanism (entry 28): the reseller's
seed list already carried dangling ids, our installer's ids landed on two of
them, and a reseller reached the secrets page. Every reinstall makes the next
collision more likely. The flaw is ASTPP's; any add-on that adds menus inherits
it.

**Our part of it, fixed both ways:**

- **Uninstall now actually strips our ids.** The previous cleanup
  `REPLACE(module_permissions, CONCAT(',',GROUP_CONCAT(id)), '')` tried to remove
  all four ids as one contiguous substring -- which never appears, because the
  ids are scattered. It removed nothing. Each id is now stripped individually
  from every userlevel with the comma-safe idiom
  `TRIM(BOTH ',' FROM REPLACE(CONCAT(',',mp,','), CONCAT(',',@id,','), ','))`,
  guarded by `FIND_IN_SET`.

- **Install no longer assumes a fresh id is unclaimed.** For each menu it creates,
  the installer first STRIPS that id from every userlevel (purging any dangling
  collision), then grants it only to the intended ones. So even if our new id
  lands on an orphan some userlevel is carrying, that userlevel does not keep it.
  This also replaces the old `NOT LIKE CONCAT('%,', id)` guard, itself a latent
  substring bug (id 67 matches inside 567). `FIND_IN_SET` is the right primitive.

**The test had been lying too.** Slice 9's "userlevel refs cleaned" joined
`menu_modules` -- already emptied by the time it ran -- so it read 0 no matter
what remained. It now captures the ids BEFORE uninstall and asserts none survive
in any userlevel afterwards, and adds two positive checks: each id is granted to
its intended userlevel ONLY, and a deliberately injected collision on an
unintended userlevel is purged by the next install.

**Not retroactive.** Ids already orphaned on a server by the OLD broken uninstall
are inert numbers (they resolve to no menu) and are only a hazard if a future
menu reuses that exact id -- which the defensive install now neutralises anyway.
They can be left; a fresh install is safe regardless.

---

## 30. The quote-time failure path (four real-server bugs, one untested branch)

A second live deployment surfaced four bugs, all downstream of one thing no test
had ever exercised: **the processor call FAILING at quote time.** Root trigger on
the box: `crypto_sandbox` was 0 while a sandbox key was configured, so the live
API answered `403 INVALID_API_KEY`. The sandbox key itself was fine.

- **bcmath was an undeclared, uninstalled dependency.** Every quote/credit/
  settlement amount goes through `bccomp`/`bcadd`/`bcsub`; bcmath is not PHP core
  and ASTPP's installer does not install it, so a stock Debian 11 top-up page
  died with *"Call to undefined function bccomp()"*. It only ever worked because
  the dev Docker image happens to install bcmath — the test environment was
  hiding the dependency. Fix: `Crypto_processor_factory::required_extensions()`
  is the single source of truth (bcmath, curl); the settings health panel checks
  each at runtime and shows CRITICAL with the apt command; INSTALL_NOTES documents
  them; `ctype_digit` was replaced with a core regex to drop one more extension;
  and **slice 12's `ext_audit_probe` statically asserts the add-on calls nothing
  from an undeclared extension** — the regression guard the missing declaration
  never had. (mbstring stays, but it already had a `substr` fallback.)

- **A failed `create_charge` stranded an OPEN row.** The row is written before
  the API call (correct — the reverse risks a paid charge with no record). But on
  failure it was left `OPEN`: three failures ate all three pending slots and
  locked the customer out for 48h. SYSTEM_REVIEW called it "an orphan the
  reconciler expires" — far too slow. Fix: a `create_charge` that throws now marks
  its row terminal `FAILED` in the same request, releasing the collision key and
  the cap slot.

- **The cap count and the pending list used two definitions of "pending".** The
  cap counted `status='OPEN'`; the list had no status filter (and its own search
  layer), so a customer was told "3 pending" against rows the list did not show —
  blocked with no way out. Fix: one definition. `count_open_topups()` and the
  pending list both read `status='OPEN'`, so every row that counts against the
  cap is a row the customer sees with a Cancel button. Proved at the boundary:
  three successful top-ups block the fourth AND all three are visible.

- **The real error was unfindable.** The customer saw "provider can't be reached"
  for a 403 INVALID_API_KEY, and `log_message('error', ...)` wrote nothing —
  `application/logs` did not exist on the host. A log you cannot rely on existing
  is not a record. Fix: the failed row records the real cause in `review_reason`
  (`create_charge_failed: http_status_403 ... INVALID_API_KEY`), which the admin
  **Billing → Crypto Payments** grid surfaces with a NEEDS REVIEW badge —
  verified against three real FAILED rows (detection reaches eyes).

**The lesson, recorded so it is not re-learned:** a green suite that only ever
drives the success path is telling you the happy path works, not that the system
does. Slice 12 exists specifically for the failure branch, with paired positives,
and the stub grew a harness-gated `create_charge` failure hook to drive it.

---

## 31. Two more from the live server: the stub was selectable, and the grid never fired

Both found by a customer trying to top up on the real box, both invisible to a
test suite that checks HTML and controller classes but never runs the page's JS.

**The test stub was an operator-selectable processor.** `available()` returned
the whole registry, including `stub` -- whose `create_charge` returns an
`about:blank#<ref>` "redirect". Selecting it (which the operator did) made every
"Next" 302 to `https://host/about:blank#...` and dead-end, while each click still
opened an OPEN row. A test double must never be a production choice. Fix:
`available()` excludes `stub` unless the harness is active (tests set the
processor directly in SQL, so they do not need it listed); `save()` validates
against `available()` so a crafted POST cannot store it; and the health panel
shows CRITICAL -- *"Active processor is not usable by customers"* -- whenever the
stored processor is not selectable. Paymento is relabelled "untested against live
-- not for production" so it is not the next wrong pick. (You never type a
NOWPayments URL: the adapter picks `api-sandbox.nowpayments.io` vs
`api.nowpayments.io` from the sandbox toggle; a sandbox key with the toggle off
is the `403 INVALID_API_KEY` from entry 30.)

**The Crypto Pending grid was blank because build_grid ran too early.** The grid
views called `build_grid("crypto_pending_grid", ...)` RAW at the top of the
`extra_head` block. That block is emitted in the `<head>`; the grid's `<table>`
lives in the content block (the `<body>`), which does not exist yet when the head
is parsed. So `build_grid` attached to nothing, made no data request, and the
grid rendered blank -- on the live server the customer saw an empty page and the
*only* network request was Google Analytics. Every core ASTPP grid view wraps the
call in `$(document).ready(...)`; ours did not. Fix: wrap it, in both grid views.

**Why the tests missed it, and the new guard.** Slice 10 renders the page over
HTTP and greps the HTML -- it never executes the JavaScript, so a grid that
fails to initialise at runtime still "contains `crypto_pending_grid`" and passes.
A faithful catch needs a headless browser the Docker suite does not have, so the
pragmatic guard is static: slice 10 now asserts `build_grid(` never appears at
column 0 in a grid view (i.e. it is always wrapped). It documents the real fix:
the honest test is a browser that asserts the `pending_json` XHR actually fires.

---

## 32. The live signature failure: NOWPayments signs JavaScript's rendering, not PHP's

**Decision.** `Nowpayments_processor` canonicalises by re-ordering the raw
lexemes of the body it was sent — values are never decoded and re-encoded —
in both deep- and shallow-sort variants (`_canonicalise_raw()`). The old
decode → `ksort` → `json_encode` canonicaliser is deleted.

**What happened.** First live payment, 2026-08. Five real IPNs arrived,
`x-nowpayments-sig` detected, all five `verified=0`, money in the wallet,
nothing credited (`crypto_webhook_event` id 9 is the pinned fixture). Direct
test on the server proved the raw-body HMAC does not match, so they sign a
re-serialisation — which we knew and had implemented per BOTH of their
official samples. What neither sample says: their signer is their Node stack.
`JSON.stringify` writes `0.00009756`; PHP's `json_encode` of the same decoded
value writes `9.756e-5`. The payload carried three such amounts. Different
bytes, different HMAC, dead gateway. The sandbox never caught it because
sandbox amounts are never below 0.0001 — the same shape as every other bug
this project has logged: dev conditions that do not exist in production.
NOWPayments' own official PHP sample has this bug.

**Why lexeme re-ordering and not a smarter re-encoder.** Their signer and
their body serialiser are the same `JSON.stringify`, so the bytes on the wire
ARE the rendering that was hashed; re-ordering them cannot miss, while a PHP
re-encoder must emulate ECMAScript number formatting forever. It also makes
verification indifferent to their "Classic" vs "All-Strings" dashboard
payload toggle (quoted scalars are lexemes too) and to PHP's unicode/slash
escaping defaults. Malformed JSON canonicalises to null and fails closed.

**Proof gate.** `tests/nowpayments_sig_lab.php` runs on the server against
the captured event and prints which candidate reproduces the real signature
(the secret never leaves the box; the canonical form's sha256 does). The
release does not ship until it reports a match, and probe section D3 pins
the exported body + canonical hash permanently. Probe section D2 holds the
regression trap: on the incident-shaped fixture, the old re-encoder's
signature must be REJECTED.

**The lab verdict (2026-08-10, two runs).** Run one, event 9: NO candidate
matched -- and the lexeme canonical sha256 equalled the raw body's, proving
NOWPayments delivers the body already key-sorted. With re-ordering ruled out
as a factor on that body, the surviving explanation was the SECRET, and that
is what it was: the stored IPN secret was stale. Run two, event 12 (same
payment redelivered after the secret was corrected, dashboard now on
All-Strings): their signature reproduced over the RAW BYTES exactly as
delivered -- and identically over lexeme-deep and lexeme-shallow, because
sorted-body canonicalisation is the identity. PHP re-encoding produced a
different form and the wrong MAC on both runs, confirming the shipped bug
independently of the secret.

Two consequences folded back in: (1) the raw bytes are now ALWAYS a
verification candidate (an HMAC under the secret over the received bytes is
the strongest authentication, not a weaker one; the sorted candidates remain
for the day a delivery arrives unsorted); (2) `sort_mode` stays `both` -- a
pre-sorted body cannot discriminate deep from shallow, so pinning one would
be a guess wearing a test's clothes. Both real bodies (event 9 Classic,
event 12 All-Strings) are pinned in probe section D3 with their
identity-property hashes and full end-to-end verification.

**Resolution: TWO SEPARATE FAULTS, one symptom.** The incident was (a) a
stale IPN secret in the database, and (b) the PHP re-encode canonicalisation
bug -- independent faults, either sufficient to reject every delivery, both
present at once. That is precisely why the lab gate ("prove it against the
captured event before shipping") earned its keep TWICE: after run one, the
canonicaliser fix alone would have shipped looking complete while the stale
secret kept the gateway exactly as dead as before -- "fixed" with the same
symptom; and run one's no-match verdict was also what surfaced the secret as
a suspect at all. Run two then killed the remaining wrong theories (the
array-replacer and All-Strings-signing hypotheses) by reproducing the real
signature, event 12, sig 79f69374...dcde6122 over canonical sha256
9f0efbba...4ffe49 = the delivered bytes. Confirmed end to end on production
2026-08-10: webhook event 13 verified=1 -> CREDITED, six delivery attempts,
exactly one ledger row -- idempotency proven on real money.

The rule this writes into PROCESSOR_CHECKLIST terms: when verification
fails, assume MULTIPLE faults until the real signature has been reproduced
from the captured evidence. Fixing the one bug you can see and shipping is
how the second one gets a free ride.

## 33. Unverified deliveries alert within minutes, and the reconcile cron ships enabled

**Decision.** `Crypto_notify::notify_unverified_events()` emails a digest of
`crypto_webhook_event` rows with `outcome='unverified'` past a stored
watermark, once per event, from every reconcile sweep. The digest carries
only our bookkeeping (event id, processor slug, time, body sha256) — never
body content, which is attacker-writable by definition. The reconcile cron
row is flipped to enabled by the 1.0.1 SQL, and the settings health panel
shows CRITICAL when either the reconcile cron or ASTPP's broadcast-email
cron is off.

**Why.** The incident in entry 32 was found by a human going looking. The
health panel already counted unverified deliveries — a panel nobody is told
to open is not a control (the reasoning that created `Crypto_notify` in the
first place, now applied to its own blind spot). A wrong secret, a rotated
secret, or a processor-side format change must surface in minutes.

**Rejected alternative: the "doorbell" loosening.** Proposed during
diagnosis: let an unverified callback still trigger the authoritative fetch,
since amounts and state come from the fetch anyway. Rejected — it would
permanently loosen a security boundary to work around a serialisation bug we
fully understood, it holds only while nothing downstream ever reads a
callback field, and it hands an anonymous POST a free outbound API call
(rate-limit exhaustion against our processor account). Verification stays a
hard gate; the gate's failures get loud instead.

## 34. The customer bears every processor fee; markup is margin, not recovery

**Decision.** `create_charge` sends `is_fee_paid_by_user: true` and
`is_fixed_rate: true` on `/v1/invoice`, controlled by the
`crypto_fee_paid_by_user` setting, default ON — including when the row is
absent, so a missed upgrade step cannot silently revert to us absorbing
fees. `'0'` is the only spelling that disables it.

**What happened.** Event 9's payload: `price_amount` 5.17 EUR,
`fee: {depositFee: 0.000218, serviceFee: 0.000031, withdrawalFee: 0.00006}`
(ETH) — all three deducted from `outcome_amount`, our side, because
merchant-pays is NOWPayments' default. Policy is the opposite.

**Costs accepted with it (their documented terms).** The payer-borne service
fee is 1% instead of the 0.5% we would absorb, and fixed-rate mode freezes
the exchange rate for 10 minutes — an unpaid payment then expires and the
customer retries.

**The conversion leak, and why it is dashboard config.** The same payment
was paid in BTC and settled in ETH: no BTC payout wallet was configured, so
NOWPayments auto-converted at ~0.5% exchange fee plus spread. No parameter
on the hosted-invoice flow controls this (`payout_currency` belongs to
external-payout calls); the fix is a payout wallet per accepted coin in
their dashboard, written into FIRST_LIVE_TOPUP.md as a required step.

**Markup.** `crypto_markup_percent` stays default 0 and its comment now says
what it is: pure house margin. With the processor charging the customer
directly, recovering fees through markup would double-charge.

## 35. Recovery for a payment with NO callback at all: deferred, with its trade-off named

**Decision.** Not built in 1.0.1. The only API route from an invoice id to
its payment ids is `GET /v1/payment/?invoiceId=`, which requires a JWT from
`POST /v1/auth` — the dashboard email and password, credentials that also
unlock payouts. Storing those in the `system` table buys automatic recovery
of a payment whose every callback was lost, at the price of keeping
payout-capable credentials in the database. Entry 33's alerting turns that
failure mode from silent into visible-within-minutes, and the manual
fallback (dashboard IPN redelivery) is documented in FIRST_LIVE_TOPUP.md.
Revisit if a real payment ever loses every callback.

## 36. Controls must be proven to REACH behaviour (two live bugs, one lesson)

Both found by the operator within hours of go-live, both the same species as
the fee-flag question: a control that exists, renders, and does nothing
anyone verified.

**(a) Settings that did not save.** The operator changed the minimum top-up
from 5 to 20 in ASTPP's settings-grid edit popup; the popup said "setting
updated successfully!" and the database never moved. Root cause is a core
ASTPP bug: `systems.php::configuration_save()` passes the numeric row id
into `system_model::edit_configuration()`, whose second parameter is
filtered as `WHERE name = ?` -- the UPDATE matches zero rows for EVERY
setting, ours and ASTPP's own, and success is reported regardless. (The
tabbed configuration page posts by field name and saves correctly; only the
grid popup is a no-op.) The core file cannot be fixed from an add-on -- an
overlay would delete it on uninstall (entry 1's rule) -- so the fix is
ownership: the add-on settings page now carries EVERY operational knob
(min/max top-up, markup, quote lifetime, reconcile batch, fee bearer,
alert switch), validates them, refuses garbage BY NAME in the redirect
rather than silently keeping the old value, and the docs say to edit crypto
settings nowhere else.

**(b) A double-click bought two invoices.** crypto_payment 16 and 17: two
identical EUR 5 top-ups in the same second. Each burned a pending slot and a
unique quoted amount for ONE intent, and the twin with a payment attempt
then aged into a confusing CLOSED_UNPAID (see below). Fix: a per-account
GET_LOCK around create plus a duplicate check -- same account, same amount,
OPEN, within 15 seconds -- that redirects the second submission to the
top-up that already exists. The lock is held through the processor call so
the second half of a real double-click lands on the SAME processor invoice,
redirect_url and all. CI2 sessions are cookie-based and serialise nothing,
so the lock is the only honest way to close the check-then-insert race; the
slice test drives it through a multi-worker PHP server because a
single-worker server would serialise the requests and pass without the lock.

**(c) EXPIRED vs CLOSED_UNPAID, named for WHO concluded it.** Both are
correct and they are different facts: EXPIRED is OUR reconciler timing out a
quote the processor was never heard from about; CLOSED_UNPAID is the
PROCESSOR reporting a terminal state that credits nothing (its expiry --
10 minutes in fixed-rate mode -- a failure, or a refund; review_reason names
which). The admin grid now says so on the status itself instead of relying
on an operator to know.

**The rule this adds to the test suite:** slice 6 section H asserts settings
reach behaviour THROUGH THE REAL SAVE PATH -- save endpoint, then database,
then the customer-visible effect (a saved minimum refuses a smaller top-up;
a saved markup changes the quote). A row that changes, or a save that
reports success, proves nothing on its own. Section I holds the
double-click property under true concurrency.

## Open items

- **Admin menu integration** — the settings page is URL-reachable only. See
  entry 1 for why; needs a non-overlay mechanism or an accepted exception.
- **NOWPayments sandbox round trip: DONE.** Ran against the real sandbox with
  genuine IPN deliveries; see entries 17 and 18. Needs
  `NOWPAYMENTS_SANDBOX_API_KEY`, `NOWPAYMENTS_SANDBOX_IPN_SECRET` and
  `CRYPTO_GATEWAY_PUBLIC_CALLBACK_URL` in the environment, plus a tunnel to the
  published port.
- **`collision_key` is never cleared.** A payment that reaches a terminal state
  should release its key (NULL does not collide in MySQL) so the amount becomes
  reusable. Belongs to settlement; not yet implemented.
- **Paymento IPN registration** — `POST /v1/payment/settings`, one-time, with
  four spellings across three sources for two fields (one of which has a
  trailing space *inside* the JSON key in Paymento's own example). Set, then
  read back via `GET` and confirm what actually stuck.
- **NOWPayments canonicalisation: RESOLVED THE HARD WAY.** The feared
  "shared misconception about the real wire format" happened on the first
  live payment — not the sort order, but the scalar rendering. See entry 32.
  The lexeme canonicaliser replaces re-encoding; `sort_mode` pinning waits on
  the lab-script verdict from the real event (expected: deep).
- **Pin `sort_mode` after the lab run: RESOLVED — it stays `both`, by
  evidence.** The lab ran twice (entry 32): event 9 exposed a stale secret,
  event 12 reproduced the real signature over the raw bytes. The body arrives
  pre-sorted, so deep vs shallow cannot be discriminated and raw is now a
  standing candidate. D3 is pinned with both real bodies. Gate passed
  2026-08-10.
- **NOWPayments JWT recovery for zero-callback payments** — deferred, entry
  35: needs dashboard email/password in settings. Alerting (entry 33) covers
  the failure mode meanwhile.
- **First Paymento testnet payment must be TRON, not Bitcoin.** BTC is UTXO and
  shows a deposit address regardless, so it cannot answer whether EVM/TRON
  checkout demands wallet-connect — the question that decides whether the
  redirect-to-checkout flow works for customers paying from exchange accounts.
