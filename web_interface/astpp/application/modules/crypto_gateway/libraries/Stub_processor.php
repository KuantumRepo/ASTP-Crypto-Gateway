<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

require_once dirname(__FILE__) . '/Crypto_processor.php';

/**
 * Crypto Gateway -- scripted processor for testing.
 *
 * The project has no test runner and Paymento has no sandbox host (testing
 * there means real testnet coin against the production API). This adapter is
 * how the settlement rules get exercised deterministically: every branch of
 * the money logic -- underpay, overpay, dust, reversal, partial-then-complete,
 * confirmations short of the requirement -- can be driven from a script
 * without waiting on a chain.
 *
 * It is inert unless the crypto_processor setting is explicitly set to 'stub',
 * and it never opens a network connection.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Stub_processor implements Crypto_processor
{
    /** @var array processor_ref => Crypto_payment_state */
    private $script = array();

    /** @var array processor_ref => int, so a ref can report differently on successive fetches */
    private $fetch_count = array();

    /** @var array processor_ref => array of Crypto_payment_state, consumed in order */
    private $sequences = array();

    /** @var string Shared secret used by verify_callback. */
    private $secret = 'stub-secret';

    public function __construct($params = array())
    {
        if (is_array($params) && isset($params['secret'])) {
            $this->secret = (string) $params['secret'];
        }
    }

    // ------------------------------------------------------------------
    // Test control surface.
    // ------------------------------------------------------------------

    public function set_secret($secret)
    {
        $this->secret = (string) $secret;
    }

    /** Make $ref always report $state. */
    public function script_state($ref, Crypto_payment_state $state)
    {
        $this->script[$ref] = $state;
    }

    /**
     * Make $ref report each state in turn on successive fetch_state() calls,
     * holding on the last one. This is how the partial-then-complete case is
     * driven: PartialPaid first, then the terminal state.
     *
     * @param string                 $ref
     * @param Crypto_payment_state[] $states
     */
    public function script_sequence($ref, array $states)
    {
        $this->sequences[$ref]   = $states;
        $this->fetch_count[$ref] = 0;
    }

    /**
     * Build the signature the stub expects, so tests can produce a valid
     * callback without duplicating the scheme.
     */
    public function sign($raw_body)
    {
        return strtoupper(hash_hmac('sha256', $raw_body, $this->secret));
    }

    // ------------------------------------------------------------------
    // Crypto_processor.
    // ------------------------------------------------------------------

    public function create_charge($req)
    {
        if (!($req instanceof Crypto_charge_request)) {
            throw new Crypto_processor_error('bad_request_object');
        }

        // Harness-only: drive the create_charge FAILURE path -- the path that
        // went untested and left OPEN rows stranded on the real server when a
        // 403 INVALID_API_KEY came back. Gated on the harness env exactly like
        // the sandbox case hook, so it can never fire in production.
        if (getenv('CRYPTO_GATEWAY_HARNESS') === '1') {
            $fail = getenv('CRYPTO_GATEWAY_STUB_CREATE_FAIL');
            if ($fail !== false && $fail !== '') {
                throw new Crypto_processor_error((string) $fail);
            }
        }

        // Deterministic, so a test can predict the ref from the order ref.
        $ref = 'stub' . substr(hash('sha256', $req->order_ref), 0, 28);

        return array(
            'redirect_url'  => 'about:blank#' . $ref,
            'processor_ref' => $ref,
            'raw'           => array(
                'order_ref'      => $req->order_ref,
                'quoted_amount'  => $req->quoted_amount,
                'quote_currency' => $req->quote_currency,
                'coin_allowlist' => $req->coin_allowlist,
            ),
        );
    }

    public function verify_callback($raw_body, $headers)
    {
        $fail = array('ok' => false, 'processor_ref' => null, 'reported_status' => null);

        $given = null;
        foreach ($headers as $name => $value) {
            if (strtolower($name) === 'x-stub-signature') {
                $given = $value;
                break;
            }
        }

        // Compute regardless, including when the header is absent, so that a
        // missing signature and a wrong one take the same amount of time.
        $calc = $this->sign($raw_body);
        if ($given === null || !hash_equals($calc, strtoupper((string) $given))) {
            return $fail;
        }

        // Only now is it safe to parse. Nothing from the body is trusted
        // beyond the reference used to look the payment up.
        $body = json_decode($raw_body, true);
        if (!is_array($body) || !isset($body['ref'])) {
            return $fail;
        }

        return array(
            'ok'              => true,
            'processor_ref'   => (string) $body['ref'],
            // Optional payment-level handle, mirroring processors whose
            // creation-time id and per-attempt id differ (see the interface).
            'fetch_ref'       => isset($body['fetch']) ? (string) $body['fetch'] : null,
            'reported_status' => isset($body['status']) ? (string) $body['status'] : null,
        );
    }

    public function fetch_state($processor_ref)
    {
        if (isset($this->sequences[$processor_ref])) {
            $i = $this->fetch_count[$processor_ref];
            $states = $this->sequences[$processor_ref];
            $this->fetch_count[$processor_ref] = min($i + 1, count($states) - 1);
            return $states[min($i, count($states) - 1)];
        }

        if (isset($this->script[$processor_ref])) {
            return $this->script[$processor_ref];
        }

        $from_file = $this->_scripted_from_file($processor_ref);
        if ($from_file !== null) {
            return $from_file;
        }

        $state = new Crypto_payment_state();
        $state->status = Crypto_payment_state::UNKNOWN;
        return $state;
    }

    /**
     * Load a scripted state from a JSON file named by the environment.
     *
     * script_state() and script_sequence() only reach code running in the same
     * PHP process as the test. The webhook is exercised over real HTTP, where
     * every request is a fresh process that never sees those calls. This is the
     * seam that lets an out-of-process test say what the processor should
     * report, without the stub ever opening a socket.
     *
     * Inert unless CRYPTO_GATEWAY_STUB_SCRIPT names a readable file.
     *
     * Format: { "<processor_ref>": { "kind": "confirmed|unconfirmed|unknown",
     *            "fiat": "25.00", "currency": "EUR",
     *            "expected": "0.001", "received": "0.001" } }
     *
     * @return Crypto_payment_state|null
     */
    private function _scripted_from_file($processor_ref)
    {
        $path = getenv('CRYPTO_GATEWAY_STUB_SCRIPT');
        if ($path === false || $path === '' || !is_readable($path)) {
            return null;
        }

        $map = json_decode((string) file_get_contents($path), true);
        if (!is_array($map) || !isset($map[$processor_ref]) || !is_array($map[$processor_ref])) {
            return null;
        }

        $spec     = $map[$processor_ref];
        $kind     = isset($spec['kind'])     ? (string) $spec['kind']     : 'confirmed';
        $fiat     = isset($spec['fiat'])     ? (string) $spec['fiat']     : '0';
        $currency = isset($spec['currency']) ? (string) $spec['currency'] : 'EUR';
        $expected = isset($spec['expected']) ? (string) $spec['expected'] : '0';
        $received = isset($spec['received']) ? (string) $spec['received'] : $expected;

        // Optional override: what fiat amount actually settled, independent of
        // the invoice amount. This is how underpay and overpay are driven
        // through the real webhook: kind=confirmed with settled below (or
        // above) fiat. Absent means "settled exactly the invoice amount".
        $settled = isset($spec['settled']) ? (string) $spec['settled'] : null;

        if ($kind === 'unconfirmed') {
            return self::unconfirmed($fiat, $currency, $expected);
        }
        // A processor that is down: the transport throws, exactly as cURL
        // would on a dead host. Exists so the reconciler's bounded-retry
        // behaviour can be exercised.
        if ($kind === 'error') {
            throw new Crypto_processor_error('scripted_transport_error');
        }

        if ($kind === 'unknown') {
            $state = new Crypto_payment_state();
            $state->status = Crypto_payment_state::UNKNOWN;
            return $state;
        }

        // Confirmed with NO per-transaction evidence: what a processor that
        // publishes no confirmation data reports, in the shape NOWPayments
        // returns it.
        //
        // This exists so the attestation policy can be exercised THROUGH the
        // webhook rather than only in isolation. The real attesting adapter
        // reaches its verdict over HTTPS, which a test cannot drive offline,
        // and the property under test -- that an attested credit is refused by
        // default, allowed only on explicit opt-in, and records which basis it
        // used -- belongs to the webhook, not to any one adapter.
        //
        // capabilities() still declares CHAIN_EVIDENCE, which is what this stub
        // normally offers. That is not a contradiction the policy can trip
        // over: enforcement reads the basis proven by the STATE, never the one
        // advertised by the registry.
        if ($kind === 'attested') {
            $state                     = new Crypto_payment_state();
            $state->status             = Crypto_payment_state::CONFIRMED;
            $state->terminal           = true;
            $state->settled_fiat       = $fiat;
            $state->confirmation_basis = Crypto_payment_state::BASIS_PROCESSOR_ATTESTATION;
            $state->fiat_requested     = $fiat;
            $state->fiat_currency      = $currency;
            $state->expected_crypto    = $expected;
            $state->received_crypto    = $received;
            $state->asset              = 'USDT';
            $state->network            = 'Tron';
            // transactions deliberately left empty -- that is the whole point.
            if ($settled !== null) {
                $state->settled_fiat = $settled;
            }
            return $state;
        }

        // kind === 'confirmed', possibly with an overridden settled amount --
        // which is how underpay and overpay reach the webhook in tests.
        $state = self::confirmed($fiat, $currency, $expected, $received);
        if ($settled !== null) {
            $state->settled_fiat = $settled;
        }
        return $state;
    }

    public function capabilities()
    {
        return array(
            'name'                      => 'stub',
            'confirmation_basis'        => Crypto_payment_state::BASIS_CHAIN_EVIDENCE,
            'supports_coin_restriction' => true,
            'quote_currencies'          => array('USD', 'EUR', 'GBP'),
        );
    }

    // ------------------------------------------------------------------
    // Convenience builders for tests.
    // ------------------------------------------------------------------

    /**
     * A fully confirmed payment: terminal status plus the per-transaction
     * evidence that Crypto_payment_state::has_confirmed_chain_evidence()
     * insists on.
     */
    public static function confirmed($fiat, $currency, $expected_crypto, $received_crypto = null)
    {
        $state                  = new Crypto_payment_state();
        $state->status          = Crypto_payment_state::CONFIRMED;
        $state->terminal        = true;
        $state->settled_fiat    = (string) $fiat;
        $state->fiat_requested  = (string) $fiat;
        $state->fiat_currency   = $currency;
        $state->expected_crypto = (string) $expected_crypto;
        $state->received_crypto = (string) ($received_crypto === null ? $expected_crypto : $received_crypto);
        $state->asset           = 'BTC';
        $state->network         = 'Bitcoin';

        $tx                        = new Crypto_chain_tx();
        $tx->tx_hash               = str_repeat('a', 64);
        $tx->amount                = $state->received_crypto;
        $tx->confirmations         = 3;
        $tx->required_confirmations = 3;
        $tx->status                = Crypto_chain_tx::COMPLETED;
        $state->transactions       = array($tx);

        return $state;
    }

    /**
     * Terminal status but the chain has not confirmed yet. Proves we do not
     * credit on a status field alone.
     */
    public static function unconfirmed($fiat, $currency, $expected_crypto)
    {
        $state = self::confirmed($fiat, $currency, $expected_crypto);
        // Derived from confirmed(), so undo what "still in the mempool" makes
        // untrue: nothing is terminal and nothing has settled.
        $state->terminal     = false;
        $state->settled_fiat = null;
        $state->transactions[0]->confirmations = 1;
        $state->transactions[0]->status        = Crypto_chain_tx::MEMPOOL;
        return $state;
    }
}
