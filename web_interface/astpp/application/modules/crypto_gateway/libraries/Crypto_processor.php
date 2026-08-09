<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- processor abstraction.
 *
 * Adding or switching a payment processor means writing one class that
 * implements Crypto_processor. It must not require a change to Crypto_credit,
 * to the webhook controller, to the customer flow, or to any table.
 *
 * Two deliberate shape decisions, both learned from the processors rather than
 * assumed:
 *
 * 1. verify_callback() receives the RAW request bytes and owns both the
 *    canonicalisation and the comparison. "HMAC-SHA256 over the raw body,
 *    uppercase hex" is a Paymento rule, not a framework rule -- NOWPayments
 *    hashes sorted-key JSON with SHA512 and compares lowercase. If this
 *    interface baked in Paymento's scheme, the second adapter could not exist.
 *
 * 2. Received amounts are reported in CRYPTO, with a fiat baseline, because
 *    that is what a processor can actually observe on-chain. Paymento's
 *    settlement reports expectedCryptoAmount / receivedCryptoAmount and a
 *    requestedFiatAmount, and no received-fiat figure at all. An interface
 *    that asked for "amount received in EUR" would be asking for a number that
 *    does not exist.
 *
 * All monetary values crossing this interface are DECIMAL STRINGS, never
 * floats. accounts.balance is decimal(20,5) and on-chain amounts run to 18
 * decimal places; neither survives a round trip through a PHP float.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
interface Crypto_processor
{
    /**
     * Open a charge with the processor.
     *
     * @param  Crypto_charge_request $req
     * @return array  ['redirect_url' => string, 'processor_ref' => string, 'raw' => array]
     * @throws Crypto_processor_error
     */
    public function create_charge($req);

    /**
     * Authenticate an inbound callback.
     *
     * Implementations MUST use hash_equals(). They MUST NOT parse the body
     * before the signature has been checked, and they MUST NOT trust any value
     * from the body other than the reference used to look the payment up.
     *
     * The returned processor_ref is the CREATION-TIME identifier -- the one
     * create_charge() returned, under which our crypto_payment row and the
     * credit ledger are keyed. One top-up request gets at most one credit,
     * regardless of how many payment attempts the customer starts under it.
     *
     * fetch_ref, optional, is the PAYMENT-LEVEL handle this delivery is about,
     * for processors whose fetch endpoint keys on something the creation call
     * never returned (NOWPayments: create returns an invoice id, the IPN and
     * GET /v1/payment/{id} key on a payment id that does not exist until the
     * customer picks a coin). Absent means "same as processor_ref". It is
     * recorded, and used to tell a redelivered settlement from a genuinely
     * new one -- it is NEVER the idempotency key.
     *
     * @param  string $raw_body Unmodified bytes from php://input
     * @param  array  $headers  Header name => value, names lowercased by the caller
     * @return array  ['ok' => bool, 'processor_ref' => string|null,
     *                 'reported_status' => string|null, 'fetch_ref' => string|null]
     */
    public function verify_callback($raw_body, $headers);

    /**
     * Authenticated server-to-server fetch. This is the ONLY source of amounts
     * and payment state. Webhook bodies are signals that something changed,
     * never data about what changed.
     *
     * @param  string $processor_ref
     * @return Crypto_payment_state
     * @throws Crypto_processor_error
     */
    public function fetch_state($processor_ref);

    /**
     * Static description of what this processor can and cannot do, so the
     * add-on can degrade honestly rather than assume.
     *
     * Recognised keys:
     *   name                     string  short machine name stored in crypto_payment.processor
     *   supports_coin_restriction bool   can the offered coin set be constrained at create time?
     *   quote_currencies         array   fiat currency codes accepted
     *
     * @return array
     */
    public function capabilities();
}

/**
 * What the customer asked for, in our terms. Amounts are decimal strings in
 * the quote currency.
 */
class Crypto_charge_request
{
    /** @var string Our own reference, echoed back by the processor. */
    public $order_ref;

    /** @var string Total the processor should collect: requested + markup + offset. */
    public $quoted_amount;

    /** @var string ISO code the quote is denominated in. */
    public $quote_currency;

    /** @var string Where the customer lands after paying. Never trusted. */
    public $return_url;

    /**
     * @var string Where the processor should POST its callbacks.
     *
     * General, despite Paymento not using it: Paymento registers one IPN URL
     * per store via a separate settings call, NOWPayments takes one per
     * invoice. An adapter that has no use for it ignores it.
     */
    public $ipn_url = '';

    /**
     * @var array Processor-specific create-time options.
     *
     * The escape hatch, and deliberately opaque. Some processors accept options
     * that have no general meaning -- NOWPayments' sandbox `case`, which drives
     * a payment through a scripted lifecycle without funds moving, is the
     * current example. Naming such a thing as a first-class field would put one
     * processor's vocabulary into the shared request object, which is the leak
     * this interface exists to prevent. Callers that set anything here are, by
     * construction, writing processor-specific code and know it.
     */
    public $processor_options = array();

    /** @var array Coin shortcuts the customer may use. Empty means no restriction. */
    public $coin_allowlist = array();

    /** @var string Optional, for the processor's receipt only. */
    public $email = '';
}

/**
 * One on-chain transaction as the processor reports it.
 */
class Crypto_chain_tx
{
    const PENDING   = 'PENDING';
    const MEMPOOL   = 'MEMPOOL';
    const IN_BLOCK  = 'IN_BLOCK';
    const COMPLETED = 'COMPLETED';
    const REVERTED  = 'REVERTED';

    public $tx_hash = null;

    /** @var string Decimal string, crypto units. */
    public $amount = '0';

    public $confirmations = 0;

    /** @var int 0 means the processor did not tell us. Treated as "unknown", never as "none needed". */
    public $required_confirmations = 0;

    public $status = self::PENDING;
}

/**
 * Normalised payment state. Built by an adapter, consumed by the add-on.
 */
class Crypto_payment_state
{
    const PENDING               = 'PENDING';
    const AWAITING_CONFIRMATION = 'AWAITING_CONFIRMATION';
    const CONFIRMED             = 'CONFIRMED';
    const PARTIAL               = 'PARTIAL';
    const FAILED                = 'FAILED';
    const EXPIRED               = 'EXPIRED';
    const REVERSED              = 'REVERSED';
    const UNKNOWN               = 'UNKNOWN';

    // ------------------------------------------------------------------
    // Confirmation basis -- what a "confirmed" payment actually rests on.
    //
    // Added after building a second adapter, which is what it was for. The
    // original model demanded per-transaction confirmation counts from every
    // processor. That was a Paymento-specific paranoia generalised into a
    // universal rule: Paymento's Speed field may be silently ignored, so their
    // word alone is not good enough. NOWPayments never accepts mempool at all
    // and exposes no per-transaction data whatsoever -- no array, no counts, no
    // hashes -- so under the old rule not one of their payments could ever have
    // been credited, and the only way to "fix" it in the adapter would have
    // been to fabricate evidence.
    //
    // So the adapter now states honestly what it can offer, and the deployment
    // decides what it will accept.
    // ------------------------------------------------------------------

    /** Per-transaction counts, checked by us against a stated requirement. */
    const BASIS_CHAIN_EVIDENCE = 'CHAIN_EVIDENCE';

    /**
     * The processor asserts the payment is confirmed and supplies no numbers to
     * check. Strictly weaker: it is the processor's word. Only meaningful when
     * their status vocabulary genuinely distinguishes detected from confirmed,
     * which is a per-processor judgement the adapter records by declaring this.
     */
    const BASIS_PROCESSOR_ATTESTATION = 'PROCESSOR_ATTESTATION';

    /** Nothing creditable. */
    const BASIS_NONE = 'NONE';

    public $status = self::UNKNOWN;

    /** @var string Fiat total the processor was asked to collect. Decimal string. */
    public $fiat_requested = '0';

    public $fiat_currency = '';

    /** @var string|null Crypto the processor expected. Decimal string. */
    public $expected_crypto = null;

    /** @var string|null Crypto actually received. Decimal string. */
    public $received_crypto = null;

    public $asset   = null;
    public $network = null;

    /** @var Crypto_chain_tx[] */
    public $transactions = array();

    /** @var array Whatever the processor returned, for the audit trail. */
    public $raw = array();

    /**
     * What the adapter CLAIMS it can offer. Never trusted on its own -- see
     * proven_basis(), which checks rather than believes.
     *
     * @var string One of the BASIS_* constants.
     */
    public $confirmation_basis = self::BASIS_NONE;

    // ------------------------------------------------------------------
    // The two questions the core asks. Everything else on this object is
    // diagnostics and audit trail; these two decide money.
    // ------------------------------------------------------------------

    /**
     * TERMINAL: the processor reports this payment finished evolving. No
     * further transactions are expected; what has landed is all that will.
     *
     * Which of a processor's statuses are terminal is declared in that
     * processor's adapter and nowhere else. The core never sees a processor
     * status string.
     *
     * @var bool
     */
    public $terminal = false;

    /**
     * SETTLED AMOUNT: the fiat value that actually landed, in the invoice's
     * quote currency, as the PROCESSOR reports it -- after their own
     * underpayment-tolerance rules, which are configured in their dashboard and
     * are theirs to apply, not ours to reimplement.
     *
     * NULL means the processor does not state a fiat figure for this payment.
     * That is an honest answer some processors give (NOWPayments publishes no
     * settled-fiat field at all for underpayments), and it credits nothing:
     * a settled amount we cannot name is not an amount we can credit.
     *
     * Decimal string, never a float.
     *
     * @var string|null
     */
    public $settled_fiat = null;

    /**
     * Chain-level evidence that the money is actually settled.
     *
     * This deliberately lives in the core rather than in the adapter. Paymento
     * is asked for Speed=1 ("wait for confirmations"), but their published
     * docs call that field `Speed` while their own OpenAPI spec calls it
     * `riskSpeed` -- and both of their official plugins send `speed`. If the
     * spec is right, that request field has been silently ignored, falling
     * back to the enum default of 0, which accepts mempool transactions.
     *
     * So for a processor that CAN supply per-transaction data, we do not rely
     * on having asked: we require the settlement data to show the
     * confirmations happened.
     *
     * @return bool
     */
    public function has_confirmed_chain_evidence()
    {
        if (empty($this->transactions)) {
            return false;
        }

        foreach ($this->transactions as $tx) {
            if ($tx->status !== Crypto_chain_tx::IN_BLOCK && $tx->status !== Crypto_chain_tx::COMPLETED) {
                return false;
            }
            // required_confirmations of 0 means the processor did not say.
            // Unknown is not the same as satisfied.
            if ((int) $tx->required_confirmations < 1) {
                return false;
            }
            if ((int) $tx->confirmations < (int) $tx->required_confirmations) {
                return false;
            }
        }

        return true;
    }

    /**
     * What this state can actually PROVE, as distinct from what the adapter
     * asserts.
     *
     * Chain evidence is verified here, not taken on the adapter's word: an
     * adapter that declares BASIS_CHAIN_EVIDENCE but supplies no usable
     * transactions proves nothing and gets BASIS_NONE. The failure direction is
     * deliberate -- claiming more than you can show buys you less, not more.
     *
     * Attestation is the honest floor for a processor whose API simply has no
     * confirmation data. It is only available to an adapter that says so
     * explicitly, and only when that processor's own state is CONFIRMED.
     *
     * @return string
     */
    public function proven_basis()
    {
        if ($this->has_confirmed_chain_evidence()) {
            return self::BASIS_CHAIN_EVIDENCE;
        }

        if ($this->terminal
            && $this->confirmation_basis === self::BASIS_PROCESSOR_ATTESTATION) {
            return self::BASIS_PROCESSOR_ATTESTATION;
        }

        return self::BASIS_NONE;
    }

    /**
     * The single predicate the credit path is allowed to use, and the whole
     * settlement rule with it:
     *
     *     CREDIT WHAT SETTLED, ONCE, WHEN TERMINAL.
     *
     * Three conditions, all processor-agnostic:
     *
     *   terminal      -- non-terminal states credit nothing, ever. Not
     *                    "probably done", not "confirmed but still moving".
     *   settled > 0   -- the processor states a positive fiat figure. NULL
     *                    (they publish no figure) and zero both credit nothing.
     *   basis         -- the report itself is trusted: chain evidence always,
     *                    the processor's bare word only by explicit opt-in.
     *
     * There is deliberately NO tolerance band and NO pro-rata arithmetic here.
     * Underpayment tolerance is a setting in each processor's dashboard,
     * applied by them BEFORE they report a settled amount -- ours to document,
     * not to compute. Underpayment is not a special case: less settled, less
     * credited (see creditable_amount()).
     *
     * DEFAULTS TO CHAIN EVIDENCE ONLY, in code, not merely in configuration.
     * A caller that passes nothing gets the strict answer.
     *
     * @param  array|null $accepted_bases BASIS_* values this deployment credits on.
     * @return bool
     */
    public function is_creditable($accepted_bases = null)
    {
        if ($accepted_bases === null || !is_array($accepted_bases) || empty($accepted_bases)) {
            $accepted_bases = array(self::BASIS_CHAIN_EVIDENCE);
        }

        if (!$this->terminal) {
            return false;
        }

        if ($this->settled_fiat === null
            || !preg_match('/^[0-9]+(\.[0-9]+)?$/', (string) $this->settled_fiat)
            || bccomp((string) $this->settled_fiat, '0', 5) <= 0) {
            return false;
        }

        // Coherence guard, not a status gate. Crediting does not branch on
        // WHICH settled label the adapter chose -- full (CONFIRMED) and
        // partial (PARTIAL) settlements credit by amount alike -- but both
        // fields of this object are the same adapter speaking, and a state
        // that declares itself terminal-and-settled while its own label says
        // "still in motion", "reversed" or "I did not understand what I saw"
        // is a contradiction. A contradictory report is a buggy adapter, and
        // a buggy adapter fails closed. (Caught by a test: an incoherent
        // hand-built state credited under the first draft of this rule.)
        if ($this->status !== self::CONFIRMED && $this->status !== self::PARTIAL) {
            return false;
        }

        $basis = $this->proven_basis();
        if ($basis === self::BASIS_NONE) {
            return false;
        }

        return in_array($basis, $accepted_bases, true);
    }

    /**
     * How much to credit: what settled, capped at what was requested.
     *
     * Underpayment: settled < requested, credit settled. Not special-cased.
     * Overpayment: settled > requested, credit requested; the caller records
     * the excess so reporting can see it. Never auto-refunded.
     *
     * @param  string $requested_amount Decimal string.
     * @return string Decimal string at 5dp.
     */
    public function creditable_amount($requested_amount)
    {
        $settled   = bcadd((string) $this->settled_fiat, '0', 5);
        $requested = bcadd((string) $requested_amount, '0', 5);

        return bccomp($settled, $requested, 5) >= 0 ? $requested : $settled;
    }
}

/**
 * Thrown by adapters for transport, auth or protocol failures. Signals
 * "try again later", never "this payment is bad".
 */
class Crypto_processor_error extends Exception
{
}
