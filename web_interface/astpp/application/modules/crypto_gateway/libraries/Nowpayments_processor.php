<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

require_once dirname(__FILE__) . '/Crypto_processor.php';

/**
 * Crypto Gateway -- NOWPayments adapter.
 *
 * ---------------------------------------------------------------------------
 * Built to stress the abstraction, and it found two real breaks
 * ---------------------------------------------------------------------------
 *
 * This processor was chosen as the second adapter because it disagrees with
 * Paymento on every axis that the interface makes assumptions about:
 *
 *                      Paymento              NOWPayments
 *   signed input       raw request body      sorted-key RE-SERIALISED JSON
 *   algorithm          SHA-256               SHA-512
 *   encoding           uppercase hex         lowercase hex
 *   callback amounts   none at all           full amounts
 *   confirmations      per-transaction       NONE -- no array, no counts
 *
 * The first of those the interface survived: verify_callback() is handed the
 * RAW bytes and owns canonicalisation itself, so re-serialising here is a
 * private matter. Had the interface pre-parsed the body, or hashed it on the
 * adapter's behalf, this adapter could not exist.
 *
 * The last one broke it, and the break was in our code rather than theirs. The
 * old rule demanded per-transaction confirmation counts from every processor.
 * NOWPayments publishes none -- no transaction array, no confirmation count, no
 * required-confirmation target, no transaction hash. The detected/confirmed
 * distinction exists only as a status transition. So no NOWPayments payment
 * could ever have been credited, and the only way to force one through would
 * have been to invent evidence. See Crypto_payment_state's BASIS_* constants
 * for how that was resolved.
 *
 * This adapter therefore declares BASIS_PROCESSOR_ATTESTATION: it is telling
 * the truth about resting on NOWPayments' word. Crediting on that word is off
 * by default and requires an explicit admin opt-in.
 *
 * The attestation is not worthless, which is why it is offered at all:
 * NOWPayments' own vocabulary separates `confirming` ("detect the funds ... on
 * the blockchain") from `confirmed` ("accumulated enough confirmations"). We
 * map only the latter forward. What we cannot do is check their arithmetic.
 *
 * ---------------------------------------------------------------------------
 * Custody
 * ---------------------------------------------------------------------------
 *
 * NOWPayments describes its payment flow as non-custodial, but funds route
 * through their infrastructure and they operate a custody product alongside it.
 * Treated here as a sandbox and interface stress test, not a production
 * processor. Nothing in this class depends on that judgement.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Nowpayments_processor implements Crypto_processor
{
    const API_LIVE    = 'https://api.nowpayments.io/v1';
    const API_SANDBOX = 'https://api-sandbox.nowpayments.io/v1';

    /** @var string */
    private $api_key;

    /** @var string IPN secret. Separate credential from the API key. */
    private $ipn_secret;

    /** @var bool */
    private $sandbox;

    /** @var int */
    private $timeout;

    /** @var callable|null Injected transport, for tests. NULL means real cURL. */
    private $transport;

    /** @var bool Shift NOWPayments' fees onto the payer. See create_charge(). */
    private $fee_paid_by_user;

    /**
     * @var string 'deep'|'shallow' -- how nested objects are ordered before
     *             hashing. See _canonicalise().
     */
    private $sort_mode;

    public function __construct($params = array())
    {
        $params = is_array($params) ? $params : array();

        $this->api_key    = isset($params['api_key']) ? (string) $params['api_key'] : '';
        $this->ipn_secret = isset($params['secret'])  ? (string) $params['secret']  : '';
        $this->timeout    = isset($params['timeout']) ? (int) $params['timeout']    : 20;
        $this->sandbox    = !empty($params['sandbox']);

        // NOWPayments' own two reference implementations disagree: their Node
        // sample sorts nested objects recursively, their PHP sample calls
        // ksort() once at the top level. For a payload containing a nested
        // object -- theirs contains `fee` -- those produce different bytes and
        // therefore different signatures. Rather than guess which their server
        // actually uses, both are tried on verification; see verify_callback().
        // This field only fixes the order for tests that want to pin one.
        //
        // (How each ordering is BUILT is a separate matter with its own live
        // failure behind it -- see _canonicalise_raw().)
        $this->sort_mode = isset($params['sort_mode']) ? (string) $params['sort_mode'] : 'both';

        $this->transport = isset($params['transport']) && is_callable($params['transport'])
            ? $params['transport'] : null;

        $this->fee_paid_by_user = !empty($params['fee_paid_by_user']);
    }

    // ------------------------------------------------------------------
    // Crypto_processor
    // ------------------------------------------------------------------

    public function create_charge($req)
    {
        if (!($req instanceof Crypto_charge_request)) {
            throw new Crypto_processor_error('bad_request_object');
        }

        $payload = array(
            'price_amount'      => $req->quoted_amount,
            'price_currency'    => strtolower($req->quote_currency),
            'order_id'          => $req->order_ref,
            'ipn_callback_url'  => $req->ipn_url,
            'success_url'       => $req->return_url,
            'cancel_url'        => $req->return_url,
        );

        // The customer picks a coin at NOWPayments' hosted invoice, so no
        // pay_currency is sent. capabilities() reports that honestly.

        // Fee bearer. On the first live payment (2026-08) NOWPayments took
        // three fees out of OUR side of a 5.17 EUR top-up -- depositFee,
        // serviceFee and withdrawalFee, all deducted from outcome_amount --
        // because the default is merchant-pays. Policy is that the customer
        // bears every processor cost, and their invoice API has an explicit
        // switch for it: is_fee_paid_by_user. Their docs tie it to fixed-rate
        // mode ("required for fixed-rate exchanges with all fees paid by
        // users"), so both flags travel together. The documented trade-offs,
        // accepted deliberately: the customer-borne service fee is 1% instead
        // of the 0.5% we would otherwise absorb, and the exchange rate is
        // frozen for only 10 minutes, after which an unpaid payment expires
        // and the customer must retry.
        //
        // What this does NOT fix: settlement-currency conversion. That is
        // controlled by which payout wallets exist in the NOWPayments
        // dashboard, not by any API parameter on this endpoint -- see
        // FIRST_LIVE_TOPUP.md ("Settle in kind").
        if ($this->fee_paid_by_user) {
            $payload['is_fixed_rate']       = true;
            $payload['is_fee_paid_by_user'] = true;
        }

        // NO `case` HERE. The sandbox rejects it on this endpoint outright:
        //
        //   POST /v1/invoice  ->  400 INVALID_REQUEST_PARAMS "case is not allowed"
        //
        // It belongs on /v1/payment and /v1/invoice-payment, which is where a
        // payment actually comes into existence. An invoice is only an offer;
        // the scripted lifecycle applies to the payment made against it.
        //
        // Driving that lifecycle is the test harness's job, not this method's:
        // create_charge is the production path and has no business being able
        // to ask for a faked settlement. See tests/run_sandbox.sh, which calls
        // /v1/invoice-payment itself.
        //
        // Found by calling the real sandbox. Every offline test passed with
        // `case` on this call, because a canned transport will accept any
        // payload you hand it -- which is the limit of what canned payloads can
        // tell you, and why this had to be run for real.

        $res = $this->_request('POST', '/invoice', $payload);

        $id = null;
        foreach (array('id', 'invoice_id', 'payment_id') as $k) {
            if (isset($res[$k]) && $res[$k] !== '') {
                $id = (string) $res[$k];
                break;
            }
        }

        if ($id === null) {
            throw new Crypto_processor_error('create_charge_failed: no id in response');
        }

        $url = isset($res['invoice_url']) ? (string) $res['invoice_url'] : '';
        if ($url === '') {
            throw new Crypto_processor_error('create_charge_failed: no invoice_url');
        }

        return array(
            'redirect_url'  => $url,
            'processor_ref' => $id,
            'raw'           => $res,
        );
    }

    /**
     * Authenticate a callback.
     *
     * NOWPayments does NOT sign the bytes it sent. It signs a re-serialisation:
     * the JSON object with its keys sorted, re-emitted. So the raw body has to
     * be restructured before hashing -- the exact opposite of Paymento, where
     * touching the body before verifying would be the bug. How it is
     * restructured matters down to the byte; see _canonicalise_raw() for the
     * live failure that rule is written in.
     *
     * That is why this interface hands the adapter the raw bytes and nothing
     * else. Canonicalisation is a per-processor rule, not a framework one.
     */
    public function verify_callback($raw_body, $headers)
    {
        $fail = array('ok' => false, 'processor_ref' => null, 'reported_status' => null);

        if ($this->ipn_secret === '') {
            return $fail;
        }

        $given = null;
        foreach ((array) $headers as $name => $value) {
            if (strtolower(str_replace('_', '-', trim((string) $name))) === 'x-nowpayments-sig') {
                $given = is_array($value) ? reset($value) : (string) $value;
                break;
            }
        }

        $body = json_decode($raw_body, true);
        if (!is_array($body)) {
            return $fail;
        }

        // Every candidate is computed whatever happens, so that a missing
        // signature costs the same as a wrong one. A canonical form of null
        // means the body did not parse as strict JSON; that candidate is
        // skipped and verification fails closed on the comparison below.
        //
        // The RAW bytes are always a candidate. Proven on the live server
        // (crypto_webhook_event id 12, 2026-08-10): with the correct secret,
        // their signature reproduces over the body exactly as delivered --
        // NOWPayments sends it already key-sorted, so their documented
        // "sorted re-serialisation" and the wire bytes are the same string.
        // The sorted candidates below cover the day a delivery arrives
        // UNSORTED while the signature still follows their documented
        // scheme; the raw candidate covers the reverse. Accepting the raw
        // form costs nothing: an HMAC under the same secret over the exact
        // bytes received is the strongest authentication available, not a
        // weaker one.
        $candidates = array($this->_sign($raw_body));
        if ($this->sort_mode === 'deep' || $this->sort_mode === 'both') {
            $canonical = $this->_canonicalise_raw($raw_body, true);
            if ($canonical !== null) {
                $candidates[] = $this->_sign($canonical);
            }
        }
        if ($this->sort_mode === 'shallow' || $this->sort_mode === 'both') {
            $canonical = $this->_canonicalise_raw($raw_body, false);
            if ($canonical !== null) {
                $candidates[] = $this->_sign($canonical);
            }
        }

        // Lowercased before comparing. NOWPayments emits lowercase hex, but hex
        // is a case-insensitive encoding: an uppercased signature is the same
        // MAC value, not a different one, so normalising costs no security --
        // a forger still has to produce the correct 128 digits -- and survives
        // any proxy or client library that changes the case in transit.
        $normalised = strtolower(trim((string) $given));

        $ok = false;
        foreach ($candidates as $calc) {
            // hash_equals on every candidate, no short circuit, so the number of
            // comparisons does not depend on which one matched.
            if (hash_equals($calc, $normalised)) {
                $ok = true;
            }
        }

        if ($given === null || !$ok) {
            return $fail;
        }

        // Identity is the INVOICE id -- the creation-time identifier that
        // create_charge() returned and crypto_payment is keyed on. One top-up
        // request, at most one credit, however many payment attempts the
        // customer starts against the invoice. The payment id is the
        // per-attempt handle: it does not exist until a coin is chosen, it is
        // what GET /v1/payment/{id} and this IPN key on, and it is returned as
        // fetch_ref -- recorded, used to distinguish a redelivery from a
        // genuinely new settlement, never the idempotency key. (purchase_id
        // groups payments across invoices and is neither.)
        //
        // Verified against a real captured delivery: the IPN body carries
        // both, e.g. "invoice_id":4898628330 alongside "payment_id":5307366508.
        $payment_id = null;
        foreach (array('payment_id', 'id') as $k) {
            if (isset($body[$k]) && $body[$k] !== '') {
                $payment_id = (string) $body[$k];
                break;
            }
        }
        if ($payment_id === null) {
            return $fail;
        }

        // A payment created directly via /v1/payment (not our flow -- ours
        // always opens an invoice) has no invoice; fall back to its own id.
        $ref = isset($body['invoice_id']) && $body['invoice_id'] !== '' && $body['invoice_id'] !== null
            ? (string) $body['invoice_id']
            : $payment_id;

        return array(
            'ok'              => true,
            'processor_ref'   => $ref,
            'fetch_ref'       => $payment_id,
            'reported_status' => isset($body['payment_status']) ? (string) $body['payment_status'] : null,
        );
    }

    // ------------------------------------------------------------------
    // The two declarations the settlement rule asks for. Declared here, in
    // this file, and nowhere else -- the core never sees these strings.
    //
    // Sources: their API doc (Postman S1a32n38), their Zendesk "Payment
    // statuses" article, and their "Best Integration Practices" blog. Key
    // quotes are inline below because they overturned our first reading.
    // ------------------------------------------------------------------

    /**
     * Statuses after which no further movement is documented.
     *
     * `partially_paid` IS terminal: "a completed payment. This status means
     * you've already received your funds, but the amount sent by your customer
     * was less than the settled price" (Zendesk). No automatic transition out
     * of it is documented anywhere -- recovery is merchant-driven (a manual
     * mark-finished button in their dashboard, which fires a fresh IPN that we
     * then act on, or a top-up payment created against the purchase_id).
     *
     * `confirmed` and `sending` are NOT terminal and NOT merchant money yet:
     * "confirmed - ... Customer's funds have accumulated enough confirmations"
     * and "sending - the funds are being sent to your personal wallet" -- but
     * only "finished - the funds have reached your personal address". A payment
     * can pass confirmed/sending and still land as partially_paid.
     */
    private static $terminal_statuses = array(
        'finished', 'partially_paid', 'failed', 'expired', 'refunded',
    );

    /**
     * Terminal statuses that credit nothing regardless of any amount field.
     */
    private static $zero_credit_statuses = array(
        'failed', 'expired', 'refunded',
    );

    public function fetch_state($processor_ref)
    {
        $res = $this->_request('GET', '/payment/' . rawurlencode((string) $processor_ref), null);

        $state = new Crypto_payment_state();
        $state->raw = $res;

        // The honest declaration. NOWPayments publishes no per-transaction
        // confirmation data of any kind, so this adapter can never offer
        // BASIS_CHAIN_EVIDENCE, and says so rather than pretending.
        $state->confirmation_basis = Crypto_payment_state::BASIS_PROCESSOR_ATTESTATION;

        $raw_status = isset($res['payment_status'])
            ? strtolower(trim((string) $res['payment_status'])) : '';

        $state->status   = $this->_map_status($raw_status);
        $state->terminal = in_array($raw_status, self::$terminal_statuses, true);

        // THE SETTLED FIAT AMOUNT, and why it is price_amount on `finished`
        // and NULL otherwise:
        //
        // There is NO documented settled-fiat field in this API. The obvious
        // candidate, `actually_paid_at_fiat`, appears in exactly one official
        // example -- where it is 0 ON A FINISHED PAYMENT -- and is otherwise
        // completely undocumented: no currency, no moment of measurement,
        // nothing. Building money logic on it would be building on a field
        // their own canonical example contradicts. The documented received
        // figures (`outcome_amount`/`outcome_currency`) are crypto, net of
        // their fees, and possibly in a DIFFERENT COIN than the invoice --
        // converting that to fiat ourselves would mean choosing an exchange
        // rate, which is processor logic this add-on refuses to own.
        //
        // What IS documented: `finished` means the invoice is satisfied under
        // their own tolerance rules -- the dashboard "payment covering"
        // setting (0-10%) absorbs fee-shaved transfers into `finished`. So on
        // `finished`, the invoice's own fiat price is the settled amount as
        // the processor judges it. On `partially_paid` funds landed but no
        // fiat figure exists, so the settled amount is honestly UNKNOWN:
        // NULL, which the core credits nothing for. Recovery for those is
        // merchant-driven in THEIR dashboard, whose mark-finished button
        // fires a fresh IPN that we then credit on.
        if ($raw_status === 'finished') {
            $state->settled_fiat = $this->_dec($res, 'price_amount', null);
        } elseif (in_array($raw_status, self::$zero_credit_statuses, true)) {
            $state->settled_fiat = '0';
        } else {
            $state->settled_fiat = null;
        }

        $state->fiat_requested = $this->_dec($res, 'price_amount', '0');
        $state->fiat_currency  = isset($res['price_currency'])
            ? strtoupper((string) $res['price_currency']) : '';

        $state->expected_crypto = $this->_dec($res, 'pay_amount', null);

        // Crypto figures kept for the audit trail and admin review of
        // partials. Never used for crediting.
        $state->received_crypto = $this->_dec($res, 'actually_paid', null);

        $state->asset   = isset($res['pay_currency']) ? strtoupper((string) $res['pay_currency']) : null;
        $state->network = isset($res['network']) ? (string) $res['network'] : null;

        // transactions stays empty. There is nothing to put in it: no array, no
        // hash, no counts. Leaving it empty is what makes has_confirmed_chain_evidence()
        // correctly report that this processor proves nothing at the chain level.

        return $state;
    }

    public function capabilities()
    {
        return array(
            'name'                      => 'nowpayments',
            // The coin is chosen by the customer at the hosted invoice.
            'supports_coin_restriction' => false,
            'quote_currencies'          => array('EUR', 'USD', 'GBP'),
            'confirmation_basis'        => Crypto_payment_state::BASIS_PROCESSOR_ATTESTATION,
        );
    }

    // ------------------------------------------------------------------
    // Signing
    // ------------------------------------------------------------------

    private function _sign($canonical_json)
    {
        return strtolower(hash_hmac('sha512', $canonical_json, $this->ipn_secret));
    }

    /**
     * Rebuild the payload the way NOWPayments hashes it: keys sorted, emitted
     * in JSON.stringify format (no whitespace) -- WITHOUT ever re-encoding a
     * value.
     *
     * Why not json_decode + ksort + json_encode, which is what their own PHP
     * sample does and what this adapter did until it rejected five real IPNs
     * on the first live payment (crypto_webhook_event id 9): their signature
     * is computed by their Node stack, and PHP does not render numbers the
     * way JavaScript does. The live payload carried actually_paid=0.00009756;
     * JSON.stringify writes 0.00009756, PHP's json_encode writes 9.756e-5.
     * Different bytes, different HMAC, verification dead -- and the sandbox
     * never showed it because sandbox amounts are never that small. PHP also
     * escapes non-ASCII by default where JavaScript does not; same class of
     * divergence, one flag away from firing.
     *
     * So values are never decoded at all. The raw body is tokenised, every
     * scalar (number, string, true/false/null) is kept as its exact source
     * byte span, and only the STRUCTURE is rebuilt: object keys sorted,
     * separators tightened to JSON.stringify's `,` and `:`. The signer and
     * the body serialiser are the same JSON.stringify on their side, so the
     * bytes they sent ARE the rendering they hashed -- reordering them cannot
     * miss. This also makes verification indifferent to their dashboard's
     * payload-format toggle (Classic numbers vs All-Strings): quoted or bare,
     * the lexeme is preserved.
     *
     * @param string $raw  The raw request body, byte-exact.
     * @param bool   $deep TRUE sorts nested objects too (their Node sample),
     *                     FALSE sorts only the top level (their older PHP
     *                     sample's single ksort).
     * @return string|null Canonical JSON, or null if $raw is not strict JSON.
     */
    private function _canonicalise_raw($raw, $deep)
    {
        $raw = (string) $raw;
        $i   = 0;
        $node = $this->_lex_value($raw, $i);
        if ($node === null) {
            return null;
        }
        $this->_lex_ws($raw, $i);
        if ($i !== strlen($raw)) {
            return null; // trailing bytes after the document
        }
        return $this->_lex_emit($node, $deep, 0);
    }

    /**
     * Parse one JSON value starting at $i, advancing $i past it.
     *
     * Returns a node -- array('t' => 'obj', 'members' => [[$decoded_key,
     * $raw_key, $child], ...]) | array('t' => 'arr', 'items' => [...]) |
     * array('t' => 'lex', 'raw' => $exact_source_bytes) -- or null on any
     * syntax error. Scalars are never decoded; 'raw' is the untouched span.
     */
    private function _lex_value($s, &$i)
    {
        $this->_lex_ws($s, $i);
        if ($i >= strlen($s)) {
            return null;
        }

        $c = $s[$i];

        if ($c === '{') {
            return $this->_lex_object($s, $i);
        }
        if ($c === '[') {
            return $this->_lex_array($s, $i);
        }
        if ($c === '"') {
            $raw = $this->_lex_string($s, $i);
            return $raw === null ? null : array('t' => 'lex', 'raw' => $raw);
        }
        if ($c === '-' || ($c >= '0' && $c <= '9')) {
            // JSON number grammar, anchored at the current offset.
            if (!preg_match('/-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/A', $s, $m, 0, $i)) {
                return null;
            }
            $i += strlen($m[0]);
            return array('t' => 'lex', 'raw' => $m[0]);
        }
        foreach (array('true', 'false', 'null') as $lit) {
            if (substr($s, $i, strlen($lit)) === $lit) {
                $i += strlen($lit);
                return array('t' => 'lex', 'raw' => $lit);
            }
        }
        return null;
    }

    /**
     * @return string|null The raw string token INCLUDING both quotes.
     */
    private function _lex_string($s, &$i)
    {
        $start = $i;
        $len   = strlen($s);
        $i++; // opening quote
        while ($i < $len) {
            $c = $s[$i];
            if ($c === '\\') {
                $i += 2; // escape: skip the escaped character blindly
                continue;
            }
            if ($c === '"') {
                $i++;
                return substr($s, $start, $i - $start);
            }
            $i++;
        }
        return null; // unterminated
    }

    private function _lex_object($s, &$i)
    {
        $i++; // '{'
        $members = array();
        $this->_lex_ws($s, $i);
        if ($i < strlen($s) && $s[$i] === '}') {
            $i++;
            return array('t' => 'obj', 'members' => $members);
        }
        // Duplicate keys collapse the way JSON.parse collapses them: the
        // first occurrence keeps its position, the last value wins.
        $seen = array();
        while (true) {
            $this->_lex_ws($s, $i);
            if ($i >= strlen($s) || $s[$i] !== '"') {
                return null;
            }
            $raw_key = $this->_lex_string($s, $i);
            if ($raw_key === null) {
                return null;
            }
            $decoded_key = json_decode($raw_key, true);
            if (!is_string($decoded_key)) {
                return null;
            }
            $this->_lex_ws($s, $i);
            if ($i >= strlen($s) || $s[$i] !== ':') {
                return null;
            }
            $i++;
            $child = $this->_lex_value($s, $i);
            if ($child === null) {
                return null;
            }
            if (isset($seen[$decoded_key])) {
                $members[$seen[$decoded_key]] = array($decoded_key, $raw_key, $child);
            } else {
                $seen[$decoded_key] = count($members);
                $members[] = array($decoded_key, $raw_key, $child);
            }
            $this->_lex_ws($s, $i);
            if ($i >= strlen($s)) {
                return null;
            }
            if ($s[$i] === ',') {
                $i++;
                continue;
            }
            if ($s[$i] === '}') {
                $i++;
                return array('t' => 'obj', 'members' => $members);
            }
            return null;
        }
    }

    private function _lex_array($s, &$i)
    {
        $i++; // '['
        $items = array();
        $this->_lex_ws($s, $i);
        if ($i < strlen($s) && $s[$i] === ']') {
            $i++;
            return array('t' => 'arr', 'items' => $items);
        }
        while (true) {
            $child = $this->_lex_value($s, $i);
            if ($child === null) {
                return null;
            }
            $items[] = $child;
            $this->_lex_ws($s, $i);
            if ($i >= strlen($s)) {
                return null;
            }
            if ($s[$i] === ',') {
                $i++;
                continue;
            }
            if ($s[$i] === ']') {
                $i++;
                return array('t' => 'arr', 'items' => $items);
            }
            return null;
        }
    }

    private function _lex_ws($s, &$i)
    {
        $len = strlen($s);
        while ($i < $len && ($s[$i] === ' ' || $s[$i] === "\t" || $s[$i] === "\n" || $s[$i] === "\r")) {
            $i++;
        }
    }

    /**
     * Emit a parsed node in JSON.stringify format: no whitespace, scalars as
     * their original bytes, object keys sorted by their decoded value (byte
     * order -- identical to Object.keys().sort() for these ASCII keys).
     * A list keeps its order: sorting it would change the data, not just its
     * presentation.
     */
    private function _lex_emit($node, $deep, $depth)
    {
        if ($node['t'] === 'lex') {
            return $node['raw'];
        }

        if ($node['t'] === 'arr') {
            $parts = array();
            foreach ($node['items'] as $item) {
                $parts[] = $this->_lex_emit($item, $deep, $depth + 1);
            }
            return '[' . implode(',', $parts) . ']';
        }

        $members = $node['members'];
        if ($depth === 0 || $deep) {
            // Keys are unique after duplicate collapse, so instability of
            // usort cannot reorder equals.
            usort($members, array($this, '_lex_key_cmp'));
        }
        $parts = array();
        foreach ($members as $m) {
            $parts[] = $m[1] . ':' . $this->_lex_emit($m[2], $deep, $depth + 1);
        }
        return '{' . implode(',', $parts) . '}';
    }

    private function _lex_key_cmp($a, $b)
    {
        return strcmp($a[0], $b[0]);
    }

    // ------------------------------------------------------------------
    // Mapping
    // ------------------------------------------------------------------

    /**
     * Status to our diagnostic vocabulary. Crediting never branches on this --
     * only on terminal + settled_fiat -- so a wrong label here mislabels a log
     * line, not a balance.
     *
     * The correction that forced the settlement-rule rewrite: our first
     * reading mapped `confirmed` and `sending` to CONFIRMED and credited on
     * them. Their own definitions say the money has NOT reached the merchant
     * in either state -- "confirmed: Customer's funds have accumulated enough
     * confirmations" (on chain, not with us), "sending: the funds are being
     * sent to your personal wallet" -- and their integration guidance is
     * explicit that `finished` "is your green light" and confirming is not to
     * be acted on. A payment can pass confirmed/sending and still land
     * partially_paid.
     */
    private function _map_status($raw)
    {
        switch ((string) $raw) {
            case 'waiting':
                return Crypto_payment_state::PENDING;

            // Seen on chain, or confirmed on chain, or in transit to the
            // merchant. None of these is merchant money yet.
            case 'confirming':
            case 'confirmed':
            case 'sending':
                return Crypto_payment_state::AWAITING_CONFIRMATION;

            case 'finished':
                return Crypto_payment_state::CONFIRMED;

            // Terminal underpayment: funds settled, less than the price.
            case 'partially_paid':
                return Crypto_payment_state::PARTIAL;

            case 'failed':
                return Crypto_payment_state::FAILED;

            case 'expired':
                return Crypto_payment_state::EXPIRED;

            case 'refunded':
                return Crypto_payment_state::REVERSED;

            // Their Node SDK mentions cancelled/canceled; the API docs do not.
            // Undocumented, so not guessed at -- UNKNOWN is not creditable and
            // is not called a reversal either.
            default:
                return Crypto_payment_state::UNKNOWN;
        }
    }

    private function _dec(array $arr, $key, $default)
    {
        if (!isset($arr[$key]) || $arr[$key] === null || $arr[$key] === '') {
            return $default;
        }

        $v = $arr[$key];
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v)) {
            return (string) $v;
        }

        $s = number_format((float) $v, 18, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        return $s === '' || $s === '-' ? '0' : $s;
    }

    // ------------------------------------------------------------------
    // Transport
    // ------------------------------------------------------------------

    private function _base()
    {
        return $this->sandbox ? self::API_SANDBOX : self::API_LIVE;
    }

    private function _request($method, $path, $payload)
    {
        $url  = $this->_base() . $path;
        $json = $payload === null ? null : json_encode($payload);

        if ($payload !== null && $json === false) {
            throw new Crypto_processor_error('request_encode_failed');
        }

        if ($this->transport !== null) {
            $raw = call_user_func($this->transport, $method, $url, $json, $this->api_key);
        } else {
            $raw = $this->_curl($method, $url, $json);
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new Crypto_processor_error('response_not_json');
        }
        return $decoded;
    }

    private function _curl($method, $url, $json)
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new Crypto_processor_error('curl_init_failed');
        }

        $opts = array(
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,

            // This call is the only source of amounts and state, so an
            // unverified peer would let anyone able to intercept DNS or routing
            // mint balance.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,

            // A redirect would carry the API key to wherever it pointed.
            CURLOPT_FOLLOWLOCATION => false,

            CURLOPT_HTTPHEADER     => array(
                'Content-Type: application/json',
                'Accept: application/json',
                'x-api-key: ' . $this->api_key,
            ),
        );

        if ($json !== null) {
            $opts[CURLOPT_POSTFIELDS] = $json;
        }

        curl_setopt_array($ch, $opts);

        $body = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $err !== '') {
            throw new Crypto_processor_error('http_error: ' . $err);
        }
        if ($code < 200 || $code >= 300) {
            // The response body carries the reason and the status code does
            // not. "http_status_400" cost a debugging round trip that
            // "case is not allowed" would have answered immediately, so the
            // body is included. Truncated because it is attacker-influenced
            // in the general case and ends up in a log.
            throw new Crypto_processor_error(
                'http_status_' . $code . ': ' . substr((string) $body, 0, 300));
        }

        return $body;
    }
}
