# Whole-system pass

Done after slice 6, before packaging. Every slice was tested against its own
criteria; this checks the seams between them. Findings are honest, not clean —
the open items at the end are real.

## 1. The customer journey, walked end to end

Run green as slice 6 section C, over real HTTP with a real login session:

1. Customer logs in, opens **Billing → Crypto TopUp**, sees the form.
2. Enters €40, submits → one `OPEN` `crypto_payment` row, markup applied,
   `redirect_url` stored, redirected toward the processor.
3. Abandons (closes the tab). The row stays `OPEN`.
4. Returns to **Billing → Crypto Pending**, sees the row with a **Resume**
   action, clicks it → redirected to the stored processor URL (asserted to be
   the *stored* URL, not merely "a redirect").
5. Pays; the processor confirms; the webhook credits. Balance 100 → 140, row
   `OPEN → CREDITED`.
6. The credit appears in `user/user_refill_report` (verified via
   `product_category=3` + `charge_type=REFILL`), and would render on the
   prepaid PDF invoice.

The return page deliberately says neither success nor failure — "payment seen,
balance updates when confirmed" — because ASTPP has no in-progress vocabulary
and a premature "success" makes people pay twice.

## 2. Every state `crypto_payment` can hold

| State | How it is entered | How it leaves | Human needed? |
|---|---|---|---|
| `OPEN` | `Cryptopay::create` inserts it before contacting the processor | → `CREDITED` (webhook/reconciler credit), `FAILED` (create_charge threw — see below), `EXPIRED` (reconciler, past quote lifetime), `CANCELLED` (customer), `CLOSED_UNPAID` (terminal-but-uncreditable settlement) | No |
| `FAILED` | `Cryptopay::_place_charge` when `create_charge` throws (e.g. 403 INVALID_API_KEY). Marked immediately, in the same request; never got a `processor_ref` | → `CREDITED` only if money genuinely arrives later (credit path does not filter on status) | Yes — `review_reason=create_charge_failed:<cause>` reaches the admin queue |
| `CREDITED` | `Crypto_settlement` on a creditable terminal state | Terminal. A *different* later settlement flags `review_reason=second_settlement` | Only if flagged |
| `EXPIRED` | reconciler, `created_at` older than `crypto_quote_lifetime` | → `CREDITED` if a late settlement arrives (webhook or the reconciler's EXPIRED look-back), or `CLOSED_UNPAID` | No |
| `CANCELLED` | `Crypto_gateway::pending_cancel`, customer action | → `CREDITED` if money genuinely arrives later (the credit path does not filter on status) | No |
| `CLOSED_UNPAID` | `Crypto_settlement` when a terminal state credits nothing (failed/expired/partial-with-no-fiat) | → `CREDITED` if a genuine settlement arrives later | Only if it recurs |

**No state is a dead-end for money.** Neither the credit UPDATE
(`WHERE id = ?`) nor the webhook's payment lookup filters on status, so a
genuinely late or reorg-recovered payment against *any* non-credited row is
still found and credited. `CANCELLED`/`EXPIRED`/`CLOSED_UNPAID` are
bookkeeping, not refusals — matching the fact that cancelling our row cannot
cancel the processor's invoice.

`review_reason` is orthogonal to status: `second_settlement`, `quote_expired`,
`cancelled_by_customer`, `terminal_without_creditable_settlement`,
`create_charge_failed:<cause>`. `second_settlement`, a flagged row, and a
`create_charge_failed` row demand human attention, and all reach the admin
queue (§3).

## 3. Every detection we built, traced to a screen

Detection that reaches no screen is worthless. Each one lands on the admin
**Billing → Crypto Payments** grid, which doubles as the review queue:

| Detected condition | Where it is set | Where a human sees it |
|---|---|---|
| Second settlement against a credited ref | `Crypto_settlement`, `review_reason=second_settlement:<ref>`, logged `error` | Admin grid, default **Needs Review** filter; **Reviewed** action records who/when |
| Terminal-but-uncreditable (`CLOSED_UNPAID`) | `Crypto_settlement` | Admin grid, filter by status |
| Expired quote | reconciler, `review_reason=quote_expired` | Admin grid, `EXPIRED` status |
| Charge creation failed (bad key, sandbox mismatch, provider down) | `Cryptopay::_place_charge`, `review_reason=create_charge_failed:<cause>`, status `FAILED` | Admin grid, **Needs Review** filter — carries the real cause (e.g. `INVALID_API_KEY`) |
| Missing PHP extension (bcmath / curl) | runtime `function_exists` check | Admin **Configuration → Crypto Gateway** health panel, CRITICAL with the apt command |
| output_buffering off / early-buffer not loaded | runtime check | Admin **Configuration → Crypto Gateway** health panel (OK/WARN/CRITICAL) |
| Confirmation basis per processor | registry + adapter | Same settings page, per-processor table |
| Webhook exceptions, 403s, headers-already-sent | `log_message('error', ...)` | Web-server error log (documented in INSTALL_NOTES) |

The one gap: log-only signals (webhook exceptions) have no screen. They are
operational, not per-payment, so the log is the right place — but an operator
must be watching it. Noted, not hidden.

## 4. The boring failures

- **Processor fails at quote time.** `create_charge` throws (provider down, or a
  403 INVALID_API_KEY from e.g. a sandbox key used against the live API). The
  customer sees "provider could not be reached". The `crypto_payment` row, which
  was inserted `OPEN` before the call, is marked `FAILED` **in the same request**
  — collision key released, cap slot freed, and the real cause written to
  `review_reason` where the admin queue surfaces it. It does **not** wait for the
  reconciler. This closes the real-server incident where three failed attempts
  left three OPEN rows, ate all three pending slots, and locked the customer out
  for 48h while the cause (a 403) vanished into a non-existent log file. Covered
  by slice 12. No money involved; recoverable.
- **Processor down at reconcile.** Bounded: 3 consecutive transport errors
  abort the run, rows rotate least-recently-tried, batch is capped. A dead
  processor costs 3 calls, not one per open row. Tested (slice 7 D).
- **Database down mid-credit.** `Crypto_credit` runs inside `trans_begin()`,
  checks `trans_status()` before commit, rolls back on any failure, under a
  named lock. A connection lost mid-transaction commits nothing and releases
  the lock with the connection. Idempotency is the ledger UNIQUE constraint, so
  a retried credit after recovery is absorbed, not doubled.
- **Customer session expires mid-payment.** The webhook needs no session, so
  the credit still lands. The customer's return hits login; after
  re-authenticating they see the credited balance and the history row. No money
  lost, nothing double-paid.

## 5. Unfinished, unverified, or resting on an assumption

Honest list.

- **NOWPayments reconciler can't recover a never-delivered first callback.**
  It holds only the invoice id; their fetch endpoint keys on the payment id,
  which does not exist until a coin is chosen. The fetch 404s (bounded error
  path) and recovery waits for an IPN. Full recovery needs their
  list-by-invoiceId endpoint, which requires dashboard email/password (JWT) in
  the database — **deliberately deferred** (DECISIONS 35). Since 1.0.1 the
  failure mode is no longer silent: unverified deliveries email a digest
  within one reconcile sweep, and a totally-lost delivery is recoverable by
  hand via dashboard IPN redelivery (FIRST_LIVE_TOPUP.md).
- **Canonicalisation assumption FAILED in production, 2026-08.** Not the
  deep-vs-shallow order — the scalar rendering. Both official samples
  re-encode the payload, and PHP renders tiny floats in scientific notation
  where their Node signer does not; five real IPNs rejected, nothing
  credited, nothing alerted. Fixed in 1.0.1 by lexeme-preserving
  canonicalisation (values keep their wire bytes, only key order is rebuilt),
  proven against the captured event by tests/nowpayments_sig_lab.php and
  pinned in probe sections D2/D3. (DECISIONS 32.) Deep-vs-shallow itself is
  still discriminated only by an unsorted live delivery; the lab run on the
  real event settles it.
- **Paymento is untested against a live endpoint.** No sandbox host exists.
  Every Paymento assertion is offline against canned payloads. The four
  documented gaps (status 6, `Revert`'s number, the header name, the speed
  field) are pinned by hedging, not by a real callback. The first testnet
  payment (TRON, per the brief) is what verifies them.
- **Paymento IPN registration is not implemented.** `POST /v1/payment/settings`,
  one-time, with four field spellings across three sources. Must be done before
  a real Paymento payment. (PROCESSOR_CHECKLIST, INSTALL_NOTES.)
- **`actually_paid_at_fiat` is undocumented.** We deliberately do not use it;
  NOWPayments `partially_paid` therefore settles NULL (credits nothing) and
  waits for a merchant mark-finished IPN. If NOWPayments ever documents a
  settled-fiat field, partials could credit automatically. Until then this is a
  manual step for underpaid NOWPayments invoices. (DECISIONS 19.)
- **Orphan OPEN rows from quote-time processor failure** hold a cap slot until
  expiry. Low impact; a customer-facing "clear failed" or a shorter expiry for
  never-redirected rows would tidy it. Not built.
- **Attestation crediting rests on the processor's word.** By design, off by
  default, but if an operator turns it on for NOWPayments, credits rest on
  NOWPayments' honesty with no on-chain check we can make. Recorded on every
  such credit so they are identifiable if trust breaks. (DECISIONS 11.)
- **The admin review queue has no bulk actions.** Notification exists:
  `Crypto_notify` emails a digest for flagged rows, and since 1.0.1 also for
  unverified webhook deliveries — both ride the reconcile cron (now shipped
  enabled) and ASTPP's broadcast-email cron, and the health panel goes
  CRITICAL if either is off. Bulk review actions remain unbuilt.
- **Log-only detections need a watcher.** Webhook exceptions and
  headers-already-sent go to the error log, not a screen. Correct for
  operational signals, but they assume log monitoring.
- **geoip in the test image is polyfilled**, not real. The journey test drives
  ASTPP's real login only because the test image stubs `geoip_country_name_by_name`.
  A production host has the extension; this is a test-environment note, not a
  product gap.
