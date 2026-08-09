# Adding a payment processor

> **Paymento is DROPPED and NOT FOR PRODUCTION.** It has no sandbox, so its
> adapter is untested against a live endpoint -- it exists only as the second
> implementation that proved this interface. Do not enable it on a live system.
> See DECISIONS.md entry 24. The checklist below is for adding a NEW processor.


Answer every question on this sheet **before writing the adapter class**. Each
one exists because skipping it has already cost this project a debugging
round trip, a wasted payment, or a vacuous test — the incidents are in
DECISIONS.md.

Answer from the docs first, then verify the marked items empirically. In this
domain official documentation is routinely wrong or self-contradictory
(Paymento: four spellings of one field, three of one header, on their own
pages; NOWPayments: their blog names the wrong HMAC algorithm, their two
reference implementations canonicalise differently, and their own finished-
payment example contradicts their only fiat-amount field). A doc answer that
cannot be checked against a live endpoint is a hypothesis, not an answer.

---

## The two questions the settlement rule asks

The core credits **what settled, once, when terminal**. Everything an adapter
does reduces to answering these two honestly. If either cannot be answered
from the processor's API, that is a finding about the processor, not a gap to
paper over in code.

### 1. Which of its statuses are TERMINAL?

Terminal means: the processor reports this payment finished evolving — no
further transactions expected, what has landed is all that will.

- List every status the API can return, including undocumented ones (compare
  the docs against the OpenAPI enum; Paymento's docs skip a value their spec
  includes).
- For each: does any documented transition lead OUT of it? "No documented
  transition" is what terminal means. Watch for merchant-driven transitions
  (NOWPayments' dashboard has a manual mark-finished button on underpaid
  payments — the payment is terminal, but a fresh IPN can still arrive after
  operator action, and the credit gate absorbs it).
- Which statuses mean "detected on chain" as opposed to "money at the
  merchant's disposal"? They are never the same status, and crediting on the
  former is the classic mistake. NOWPayments' `confirmed` means confirmed *on
  chain*, and `sending` means *in transit to the merchant* — their guidance is
  explicit that only `finished` is the green light. We initially credited on
  both. The docs were right and our reading was wrong.
- Which terminal statuses credit nothing regardless (failed, expired,
  refunded/reversed)?

### 2. Which field carries the SETTLED FIAT amount?

The fiat value that actually landed, in the invoice's quote currency, after
the processor's own tolerance rules.

- Quote the doc definition of the field. If there is no textual definition —
  only appearances in examples — treat it as undocumented and do not build on
  it. `actually_paid_at_fiat` appears in exactly one official NOWPayments
  example, where it is **0 on a finished payment**; it has no definition
  anywhere. We nearly built on it.
- If the processor reports received amounts only in crypto (possibly net of
  their fees, possibly in a different coin than the invoice — NOWPayments'
  `outcome_amount` is both), the honest adapter answer for states without a
  fiat figure is **NULL: settled amount unknown, credit nothing**. Converting
  crypto to fiat ourselves means choosing an exchange rate, which is processor
  logic this add-on refuses to own.
- A processor whose "invoice satisfied" status is itself the tolerance verdict
  (Paymento's `Approve`, NOWPayments' `finished` under their "payment
  covering" setting) settles the invoice's own fiat amount on that status.
  That is their tolerance working for us, where it belongs.

### What does this processor's TERMINAL status assert about tolerance?

The question that produced the right NOWPayments answer. When their terminal
success status fires, whose tolerance judgement does it embed? NOWPayments'
`finished` means "satisfied under my payment-covering setting"; Paymento's
`Approve` means "satisfied under my rules, verified by your call". If the
terminal status IS the tolerance verdict, the invoice's own fiat amount is the
settled amount on that status, and the processor's dashboard is where
tolerance lives. If a processor's terminal status asserts nothing about
tolerance, it cannot answer question 2 by status alone -- find the field, or
the answer is NULL.

### The tolerance rule that follows

**We do not compute underpayment tolerance. Ever.** Every supported processor
has a dashboard setting for it (NOWPayments: Settings → Payment details →
payment covering, 0–10%; document the equivalent for each new processor). It
is applied by them before they report; underpayment past their tolerance
settles less and credits less. Our job is to document the setting, not to
reimplement it.

---

## Identity and idempotency

- What identifier is **stable across delivery retries**? (Not the delivery id.)
- Does the reference the create call returns match the one the callback
  carries? NOWPayments' invoice id and payment id are different objects, and
  the payment id does not exist until the customer picks a coin. Paymento's
  Token is one identifier throughout. This decides what `processor_ref` holds
  and must be answered **before** the customer flow, not during.
- What groups multiple payments against one order (NOWPayments `purchase_id`)?
  It is never the idempotency key.

## Callback authentication

- Algorithm, and what EXACTLY is signed: the raw request bytes, or a
  re-serialisation (sorted keys? escaped slashes?). If their reference
  implementations disagree, accept every variant their own code produces, with
  `hash_equals` on each, no short circuit.
- The exact header name — then capture a real delivery and read the actual
  name off it before trusting any spelling in the docs.
- Signature encoding and case. Hex is case-insensitive; normalise, never
  reject a case variant of a valid MAC.
- Does the callback carry amounts? Regardless: **amounts and state come only
  from the authenticated server-to-server fetch.** The callback is a signal.
- Is the secret a separate credential from the API key? (OxaPay reuses the API
  key as the HMAC secret — one credential to rotate instead of two.)

## Server-to-server fetch

- Is it a pure read, or a state mutator? (Paymento's verify moves Paid →
  Approve on first success.) A mutator must still be idempotent on repeat, or
  the webhook and the reconciler cannot both call it.
- Does a failure response distinguish "bad reference" from "not paid yet"?
  (Paymento's `success:false` means both; branching on it turns "not yet"
  into "this payment is bad".)
- Include the response body in error messages. `http_status_400` cost a
  debugging round trip that `"case is not allowed"` answers instantly.

## Sandbox — REQUIRED, not preferred

**A processor with no working sandbox does not get an adapter until someone
explicitly accepts testing with real coin.** OxaPay fails this gate today:
its advertised sandbox host does not resolve, and its sandbox flag has no way
to force a terminal state.

- Verify the sandbox host answers, TODAY, yourself.
- Verify your key against an endpoint that actually authenticates — first
  prove a garbage key is rejected there. (`/v1/currencies` on NOWPayments'
  LIVE host answers 200 to any key at all; a "my key works" check against it
  proves nothing.)
- Verify the key is sandbox-ONLY: it must be rejected by the production API.
- How do you force each terminal state without funds? On which call? (The
  NOWPayments `case` parameter is rejected on `/v1/invoice`; it belongs on the
  payment calls. Their sandbox rejects misplacements loudly — use that.)
- Does the sandbox deliver real IPNs?

## Confirmation basis

- Does the status/fetch response expose per-transaction confirmation counts
  AND a required-confirmation target? Both, verified by us →
  `BASIS_CHAIN_EVIDENCE`. Anything less → `BASIS_PROCESSOR_ATTESTATION`,
  declared honestly, credited only behind the admin opt-in.
- If the processor takes a "wait for confirmations" flag at create time,
  send it in every spelling their sources use, and still do not trust it:
  asking is not being answered.

## Paperwork

- Registry entry in `Crypto_processor_factory` (allowlist key, file, class,
  label, basis) and a per-processor API-key setting name.
- Offline probe: signature matrix, status → (terminal, settled) table,
  creditability gates. Live round trip in `run_sandbox.sh` style: every
  scripted case must reach a **verdict** — "nothing was credited" is only
  meaningful alongside proof the payment was evaluated.
- A DECISIONS.md entry for anything where sources disagreed and the adapter
  hedges.
