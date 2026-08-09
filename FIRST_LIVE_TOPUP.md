# First live top-up — a checklist you follow, not a document you read

Terminal open, admin panel open. This is for **NOWPayments**, the one
production-ready processor. Do it with a **small** real amount (a euro or two).
Every "check" step tells you not just whether it worked, but whether it worked
for the RIGHT reason.

`sq()` below means: run this SQL against the ASTPP database
(`mysql -u<user> -p <dbname> -e "..."`). Replace `<ACC>` with the paying
account's `accounts.id`.

---

## 0. Pre-flight (before spending anything)

**0.1 Confirm the install registered.**
```
SELECT package_name, version FROM addons WHERE package_name='crypto_gateway';
-- expect: crypto_gateway | 1.0.0
SELECT COUNT(*) FROM information_schema.tables
  WHERE table_name IN ('crypto_credit_ledger','crypto_payment','crypto_webhook_event');
-- expect: 3
```

**0.2 Configure the processor.** Admin → Configuration → Crypto Gateway:
- Payment processor = **NOWPayments**
- NOWPayments API key = your **live** key
- Webhook signing secret = your NOWPayments **IPN secret** (a different value)
- **Credit on processor attestation = ON.** NOWPayments publishes no on-chain
  confirmation data, so it credits on its own word. With this OFF it will never
  credit anything. This is a deliberate trust decision — see DECISIONS.md #11.

Then confirm settings landed and sandbox is off:
```
SELECT name, IF(name LIKE '%secret%' OR name LIKE '%api_key%', LEFT(value,4), value)
  FROM `system` WHERE name IN
  ('crypto_processor','crypto_accept_attestation','crypto_sandbox','crypto_nowpayments_api_key','crypto_webhook_secret');
-- crypto_processor=nowpayments, crypto_accept_attestation=1, crypto_sandbox=0,
-- the two credentials non-empty
```

**0.3 The health panel must be green.** On that same settings page:
- "Webhook response is constant" — if it says CRITICAL, the endpoint is
  answering with default headers and the signature check is weakened. Fix
  `output_buffering` in php.ini before going further (INSTALL_NOTES.md).
- The confirmation-basis line will WARN that credits may rest on the
  processor's word. That is expected for NOWPayments with attestation on.

**0.4 Register the IPN URL with NOWPayments.** Our webhook is
`<base_url>/crypto_gateway/cryptowebhook/nowpayments`. For NOWPayments the
callback URL is sent per invoice by our code, so there is nothing to register in
their dashboard — but the URL must be **publicly reachable** and HTTPS. Confirm
from OUTSIDE your network:
```
curl -i -X POST https://<your-host>/crypto_gateway/cryptowebhook/nowpayments -d '{}'
-- expect: HTTP 200, empty body, Content-Type: text/plain. A 404/redirect/HTML
-- page means the route or TLS is wrong -- fix before paying.
```

**0.5 Enable the reconciler cron.** It is the only recovery path if an IPN is
lost. Cron Settings → Crypto Reconcile → enable (it ships disabled).
```
SELECT name, status FROM cron_settings WHERE name='Crypto Reconcile';
-- status should be 1 (enabled)
```

**0.6 Snapshot the starting balance.**
```
SELECT id, number, balance, posttoexternal FROM accounts WHERE id=<ACC>;
-- posttoexternal MUST be 0 (prepaid). Note the balance.
```

---

## 1. Make the payment

As the customer (account `<ACC>`): **Billing → Crypto TopUp** → enter a small
amount → Continue. You are redirected to NOWPayments' hosted page. Pay with real
crypto and let it confirm on chain.

**1.1 Immediately after clicking Continue, before paying, confirm we recorded
the intent** (this proves the redirect wasn't blind):
```
SELECT id, order_ref, processor_ref, requested_amount, quoted_amount, status,
       redirect_url IS NOT NULL AS has_redirect, created_at
  FROM crypto_payment WHERE accountid=<ACC> ORDER BY id DESC LIMIT 1;
```
Expect: one row, `status=OPEN`, `has_redirect=1`, `quoted_amount` slightly above
`requested_amount` (markup + the random offset). **Note the `processor_ref`** —
for NOWPayments this is the **invoice id**. The balance has NOT moved yet, and
must not.

---

## 2. After it confirms on chain — verify it worked for the RIGHT reason

Give it a few minutes (chain confirmations + IPN delivery). Then, in order:

**2.1 The delivery arrived and was authentic.**
```
SELECT id, received_at, verified, outcome, signature_header_name, processor_ref, crypto_payment_id
  FROM crypto_webhook_event ORDER BY id DESC LIMIT 5;
```
Expect at least one row with `verified=1`. `outcome` progresses across
deliveries; the final one should be `CREDITED`. `verified=0` means the signature
did not match — wrong IPN secret (see §3). No rows at all means no IPN arrived
(see §3).

**2.2 The payment row settled correctly.**
```
SELECT status, credited_amount, overpaid_amount, shortfall_amount,
       settled_ref, collision_key IS NULL AS key_released, credited_at
  FROM crypto_payment WHERE accountid=<ACC> ORDER BY id DESC LIMIT 1;
```
Expect: `status=CREDITED`; `credited_amount` = what the customer requested;
`overpaid_amount`/`shortfall_amount` = 0.00000 for an exact payment;
`settled_ref` = the NOWPayments **payment id** (distinct from the invoice id in
`processor_ref` — this is the per-attempt handle); `key_released=1`.

**2.3 The ledger shows exactly one credit — this is the idempotency record.**
```
SELECT processor, processor_ref, accountid, credited_amount, payment_transaction_id, created_at
  FROM crypto_credit_ledger WHERE accountid=<ACC> ORDER BY id DESC LIMIT 3;
```
Expect exactly ONE row for this payment: `processor=nowpayments`,
`processor_ref` = the invoice id (matches `crypto_payment.processor_ref`),
`credited_amount` = requested. Two rows for one payment would be a
double-credit — it cannot happen (UNIQUE `uq_credit_once`), but this is where
you would see it.

**2.4 The credit went through ASTPP's real payment chain, and the BASIS is
recorded.**
```
SELECT pt.transaction_id, pt.amount, pt.payment_method, pt.transaction_details
  FROM payment_transaction pt
  WHERE pt.id = (SELECT payment_transaction_id FROM crypto_credit_ledger
                 WHERE accountid=<ACC> ORDER BY id DESC LIMIT 1);
```
Expect one row. **`transaction_details` must contain
`"confirmation_basis":"PROCESSOR_ATTESTATION"`** and `"confirmation_processor":"nowpayments"`
and `"settled_fiat":...`. This is the record that this credit rested on
NOWPayments' word rather than verified chain evidence — if their honesty is ever
in question, this is how you find every payment that trusted it.

**2.5 The invoice was generated (prepaid accounts).**
```
SELECT i.id, i.invoice_prefix, i.number, id2.charge_type, id2.credit, id2.description
  FROM invoices i JOIN invoice_details id2 ON id2.invoiceid = i.id
  WHERE i.payment_id = (SELECT payment_transaction_id FROM crypto_credit_ledger
                        WHERE accountid=<ACC> ORDER BY id DESC LIMIT 1);
```
Expect an invoice with an `invoice_details` line of `charge_type=REFILL` and
`credit` = the credited amount.

**2.6 The balance moved by exactly the requested amount — no more, no less.**
```
SELECT balance FROM accounts WHERE id=<ACC>;
-- expect: starting balance (from 0.6) + requested_amount, to 5 decimals.
```
If it moved by the QUOTED amount instead of the requested amount, that is a bug
— the customer must be credited what they asked for, not what they paid
(markup + offset are ours).

**2.7 It appears in the reports the customer and admin see.**
- Customer: **Billing → Refill Report** (`user/user_refill_report`) — the top-up
  is listed with its amount and description.
- Admin: **Reports → Refill Report** (`reports/refillreport`) — note the default
  date filter is *today, server local time*; if you don't see it, widen the
  date search.
- The customer's **PDF invoice** shows the REFILL as a credit line.
```
SELECT COUNT(*) FROM payment_transaction pt JOIN invoice_details i ON pt.id=i.payment_id
  WHERE pt.accountid=<ACC> AND i.product_category=3 AND i.charge_type='REFILL';
-- >= 1 confirms it will appear in both refill reports.
```

If 2.1 through 2.7 all hold, the top-up worked for the right reason.

---

## 3. If the balance did NOT move

Do not re-pay. Work down this tree — it tells you which of three very different
situations you are in.

**First, read the payment row's status:**
```
SELECT status, review_reason FROM crypto_payment WHERE accountid=<ACC> ORDER BY id DESC LIMIT 1;
```

### Case A — status is still `OPEN`: "still confirming" or "webhook never arrived"

The payment has not been credited yet. Two sub-cases; the webhook-event table
tells them apart:
```
SELECT id, received_at, verified, outcome FROM crypto_webhook_event
  WHERE processor_ref = (SELECT processor_ref FROM crypto_payment WHERE accountid=<ACC> ORDER BY id DESC LIMIT 1)
     OR crypto_payment_id = (SELECT id FROM crypto_payment WHERE accountid=<ACC> ORDER BY id DESC LIMIT 1);
```

- **Rows exist, latest `outcome` is `not_creditable`, `verified=1`** →
  **STILL CONFIRMING.** We received a delivery and asked NOWPayments; they have
  not reported the payment as `finished` yet. Check the NOWPayments dashboard —
  the payment will be `waiting` or `confirming`. Nothing is wrong. Wait. The
  reconciler will also re-check it each sweep and credit it the moment
  NOWPayments reports `finished`.

- **No rows at all** → **WEBHOOK NEVER ARRIVED.** Check the NOWPayments
  dashboard: if it shows the payment as `finished` there but we have no event,
  the IPN did not reach us (firewall, TLS, wrong URL, or NOWPayments retry
  exhausted). This is recoverable without the customer doing anything — the
  reconciler cron fetches state directly and will credit it on its next run.
  Confirm the cron is enabled (§0.5) and watch:
  ```
  -- force one reconcile run manually if you cannot wait for the cron:
  curl -s "https://<your-host>/crypto_gateway/cryptoreconcile/run"
  -- then re-check crypto_payment.status
  ```
  Also verify the callback URL is reachable from outside (§0.4). NOTE: for
  NOWPayments a payment that never delivered its FIRST callback cannot be
  reconciled by invoice id alone (SYSTEM_REVIEW.md open item) — if this is the
  very first callback and it was lost, you may need to trigger a redelivery from
  the NOWPayments dashboard.

### Case B — rows exist but `verified=0`: "something is broken" (auth)

The signature did not match. The IPN secret configured here does not match the
one NOWPayments is signing with. Re-copy the IPN secret from the NOWPayments
dashboard into Admin → Configuration → Crypto Gateway. Do NOT guess it — a
wrong secret rejects every callback silently (by design; a forged one looks the
same). Nothing will ever credit until it matches.

### Case C — `outcome='exception'` on any recent event: "something is broken" (us)

```
SELECT COUNT(*) FROM crypto_webhook_event
  WHERE outcome='exception' AND received_at > NOW() - INTERVAL 24 HOUR;
```
A non-zero count (also shown on the settings health panel) means our code threw
while handling a delivery — most likely `fetch_state` could not reach
NOWPayments (network) or the API key is wrong. Check the web-server error log
for `crypto_gateway: webhook exception:` — the message includes NOWPayments'
own response, e.g. `403 INVALID_API_KEY` (wrong or sandbox key), which tells you
exactly what to fix.

### Case D — status is `CLOSED_UNPAID` or a review flag is set

```
SELECT status, review_reason, reviewed_at FROM crypto_payment WHERE accountid=<ACC> ORDER BY id DESC LIMIT 1;
```
- `CLOSED_UNPAID` with `terminal_without_creditable_settlement: ...` → the
  processor reported a terminal state that credited nothing (failed, expired, or
  an underpayment with no fiat figure). The status string names which. If it was
  an underpayment where funds actually arrived, resolve it in the NOWPayments
  dashboard (their mark-finished button), which fires a fresh IPN we then credit.
- `second_settlement:<ref>` → a second, distinct payment landed against an
  already-credited reference: money received that we did not auto-credit,
  deliberately, so it cannot double-credit. This needs a human. It is on the
  admin **Billing → Crypto Payments** queue (Needs Review filter) and an email
  was queued to the company address.

---

## The one-line summary of the diagnosis

- `crypto_payment.status` tells you WHERE the payment is.
- `crypto_webhook_event` tells you WHETHER we heard from the processor and
  whether the signature was good.
- The NOWPayments dashboard tells you what THEY think happened.
- Disagreement between those three is the bug, and which pair disagrees tells
  you whose side it is on.
