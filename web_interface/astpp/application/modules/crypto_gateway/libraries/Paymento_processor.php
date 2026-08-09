<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

require_once dirname(__FILE__) . '/Crypto_processor.php';

/**
 * Crypto Gateway -- Paymento adapter.
 *
 * !! DROPPED / NOT FOR PRODUCTION USE. Untested against any live Paymento
 * !! endpoint (they have no sandbox). Kept solely as the second adapter that
 * !! proved the processor interface. Enabling crypto_processor=paymento on a
 * !! live system runs unverified code on a money path. See DECISIONS.md #24.
 *
 * ---------------------------------------------------------------------------
 * Paymento's own sources contradict each other. This class is written to the
 * disagreements, not to any single one of them.
 * ---------------------------------------------------------------------------
 *
 * Every hedge below exists because two or more official sources disagree, and
 * picking one would silently break a real money path. Sources referenced:
 *
 *   D  docs.paymento.io
 *   S  paymento-integration-guide/swagger.json (OpenAPI 3.0.1)
 *   W  paymento-woocommerce-plugin
 *   H  paymento-whmcs-plugin
 *   O  paymento-opencart-plugin
 *
 * 1. THE SPEED FIELD HAS FOUR SPELLINGS.
 *    D says `Speed` (int, not nullable). S says `riskSpeed`. W and H send
 *    `speed`. O sends `Speed`. Semantics agree: 0 accepts mempool, 1 waits for
 *    confirmations. We must never send 0 -- that is a double-spend hole -- and
 *    "the field we sent was ignored because we spelled it wrong" is
 *    indistinguishable from success until someone double-spends us.
 *    So all three spellings are sent, all set to 1.
 *
 *    Even then we do not trust that it worked. Crypto_payment_state requires
 *    per-transaction chain evidence before anything is creditable, precisely
 *    because a silently ignored Speed falls back to the enum default of 0.
 *    Asking is not the same as being answered.
 *
 * 2. THE SIGNATURE HEADER HAS THREE SPELLINGS ON ONE PAGE.
 *    D's header table and pseudo-code say `X-HMAC-SHA256-SIGNATURE`; D's prose
 *    says `X-Hmac-Sha256-Signature`; D's curl example says
 *    `HMAC_SHA256_SIGNATURE` -- no X- prefix, underscores. That third one is
 *    not a case variant, it is a different name. The three official plugins
 *    each hedge differently, which says they all hit this.
 *    We match case-insensitively, treat - and _ as equivalent, and accept the
 *    name with or without the X- prefix.
 *
 * 3. THE SIGNATURE'S CASE IS DISPUTED.
 *    D step 4 says uppercase hex. H and O uppercase. W lowercases BOTH sides
 *    before comparing -- so the official plugins do not agree on what is
 *    actually on the wire. We normalise both sides to one case and then use
 *    hash_equals. D's own sample uses ==; we do not.
 *
 * 4. THE CALLBACK CARRIES NO AMOUNT. Confirmed across D and S. Body is
 *    {Token, PaymentId, OrderId, OrderStatus, AdditionalData} and nothing else.
 *    This suits us: amounts can only come from the authenticated fetch.
 *
 * 5. ORDER STATUS IS AN INT IN THE CALLBACK AND A STRING FROM VERIFY.
 *    D types verify's orderStatus as a string ("Approve"); S types it as an
 *    integer enum; the callback demonstrably sends an integer. Both are parsed.
 *
 * 6. STATUS 6 IS UNDOCUMENTED AND `Revert` HAS NO NUMBER.
 *    S's enum is explicitly [0..9]; D's list skips 6, and names a `Revert`
 *    status with no numeric value. It is circumstantially likely that 6 is
 *    Revert. We do NOT assume that: 6 maps to UNKNOWN, which is not creditable
 *    and is not treated as a reversal either. Guessing wrong in either
 *    direction is worse than admitting we do not know. Pin it from a real
 *    payload -- crypto_webhook_event records every one.
 *
 * 7. VERIFY IS A STATE MUTATOR.
 *    D: the first successful verify moves Paid -> Approve. So fetch_state() is
 *    not a pure read for this processor. It is idempotent afterwards, which is
 *    what makes it safe to call from a retrying webhook and a reconciler.
 *
 * 8. success:false DOES NOT MEAN "BAD TOKEN".
 *    An invalid token returns success:false with message "Invalid Token" and no
 *    settlement. But success is also false whenever the order simply is not in
 *    Approve yet, which is the normal case mid-payment. Branching on success
 *    alone would turn "not paid yet" into "this payment is bad".
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Paymento_processor implements Crypto_processor
{
    const API_BASE  = 'https://api.paymento.io/v1';
    const GATEWAY   = 'https://app.paymento.io/gateway';

    /** Wait for confirmations. Hardcoded by requirement: 0 accepts mempool. */
    const SPEED_WAIT_FOR_CONFIRMATIONS = 1;

    /** Order status values. See note 6 on the two gaps. */
    const ST_INITIALIZE        = 0;
    const ST_PENDING           = 1;
    const ST_PARTIAL_PAID      = 2;
    const ST_WAITING_TO_CONFIRM = 3;
    const ST_TIMEOUT           = 4;
    const ST_USER_CANCELED     = 5;
    const ST_PAID              = 7;
    const ST_APPROVE           = 8;
    const ST_REJECT            = 9;

    /** @var string */
    private $api_key;

    /** @var string */
    private $hmac_secret;

    /** @var int Seconds. */
    private $timeout;

    /** @var callable|null Injected transport, for tests. NULL means real cURL. */
    private $transport;

    public function __construct($params = array())
    {
        $params = is_array($params) ? $params : array();

        // Paymento issues the API key and the HMAC secret as separate
        // credentials, which is what makes rotation possible without a code
        // deployment. They are stored separately for the same reason.
        $this->api_key     = isset($params['api_key'])     ? (string) $params['api_key']     : '';
        $this->hmac_secret = isset($params['secret'])      ? (string) $params['secret']      : '';
        $this->timeout     = isset($params['timeout'])     ? (int) $params['timeout']        : 20;

        // A seam, not a feature: it lets the status mapping and the signature
        // rules be tested against canned payloads without a network, a sandbox,
        // or testnet coin. Paymento has no sandbox host.
        $this->transport = isset($params['transport']) && is_callable($params['transport'])
            ? $params['transport']
            : null;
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
            'fiatAmount'   => $req->quoted_amount,
            'fiatCurrency' => $req->quote_currency,
            'orderId'      => $req->order_ref,

            // ReturnUrl vs returnUrl: D uses both spellings in different
            // places and the plugins split. Send both.
            'ReturnUrl'    => $req->return_url,
            'returnUrl'    => $req->return_url,

            // See note 1. All three, never 0.
            'Speed'        => self::SPEED_WAIT_FOR_CONFIRMATIONS,
            'speed'        => self::SPEED_WAIT_FOR_CONFIRMATIONS,
            'riskSpeed'    => self::SPEED_WAIT_FOR_CONFIRMATIONS,
        );

        if ($req->email !== '') {
            $payload['EmailAddress'] = $req->email;
            $payload['emailAddress'] = $req->email;
        }

        $res = $this->_post('/payment/request', $payload);

        // Here success IS meaningful: this call either created an order or did
        // not. Unlike verify, there is no "not yet" state to confuse it with.
        if (empty($res['success']) || !isset($res['body']) || !is_string($res['body']) || $res['body'] === '') {
            throw new Crypto_processor_error('create_charge_failed: '
                . (isset($res['message']) ? (string) $res['message'] : 'no message'));
        }

        $token = $res['body'];

        return array(
            'redirect_url'  => self::GATEWAY . '?token=' . rawurlencode($token),
            'processor_ref' => $token,
            'raw'           => $res,
        );
    }

    public function verify_callback($raw_body, $headers)
    {
        $fail = array('ok' => false, 'processor_ref' => null, 'reported_status' => null);

        if ($this->hmac_secret === '') {
            // No secret means nothing can be authenticated. Refusing everything
            // is the only safe answer.
            return $fail;
        }

        $given = $this->_find_signature_header($headers);

        // Computed even when the header is absent, so a missing signature and a
        // wrong one cost the same time.
        $calc = strtoupper(hash_hmac('sha256', $raw_body, $this->hmac_secret));

        if ($given === null || !hash_equals($calc, strtoupper(trim($given)))) {
            return $fail;
        }

        // Only now is parsing safe, and even now nothing is trusted beyond the
        // reference used to look our own record up.
        $body = json_decode($raw_body, true);
        if (!is_array($body)) {
            return $fail;
        }

        $token = $this->_first_key($body, array('Token', 'token'));
        if ($token === null || $token === '') {
            return $fail;
        }

        $status = $this->_first_key($body, array('OrderStatus', 'orderStatus'));

        return array(
            'ok'              => true,
            'processor_ref'   => (string) $token,
            'reported_status' => $status === null ? null : (string) $status,
        );
    }

    public function fetch_state($processor_ref)
    {
        $res = $this->_post('/payment/verify', array('token' => (string) $processor_ref));

        $state      = new Crypto_payment_state();
        $state->raw = $res;

        $body = isset($res['body']) && is_array($res['body']) ? $res['body'] : array();

        // See note 8: an invalid token is identifiable by its message and by
        // the absence of settlement, NOT by success being false.
        $message = isset($res['message']) ? (string) $res['message'] : '';
        if (stripos($message, 'invalid token') !== false) {
            $state->status = Crypto_payment_state::UNKNOWN;
            return $state;
        }

        $state->status = $this->_map_status(
            isset($body['orderStatus']) ? $body['orderStatus'] : null);

        // ------------------------------------------------------------------
        // The two declarations the settlement rule asks for, in Paymento's
        // vocabulary. Declared here and nowhere else.
        //
        // Terminal: Approve, Reject, Timeout, UserCanceled, Revert. NOT
        // PartialPaid -- their flow keeps monitoring an underpaid order until
        // it times out or completes, so a partial is still in motion.
        //
        // Settled fiat: only Approve states one, and it is the requested
        // amount -- Approve is Paymento's own judgement that the invoice is
        // satisfied, applied AFTER their tolerance rules. They publish no
        // received-fiat figure at all (only received crypto), so for every
        // other terminal state the honest figure is zero. This is their
        // documented model working for us: tolerance is theirs to apply,
        // Approve is the word for "it was applied and passed".
        // ------------------------------------------------------------------
        $state->terminal = in_array($state->status, array(
            Crypto_payment_state::CONFIRMED,   // Approve
            Crypto_payment_state::FAILED,      // Reject, UserCanceled
            Crypto_payment_state::EXPIRED,     // Timeout
            Crypto_payment_state::REVERSED,    // Revert
        ), true);

        $settlement = isset($body['settlement']) && is_array($body['settlement'])
            ? $body['settlement'] : array();

        if ($state->status === Crypto_payment_state::CONFIRMED) {
            $state->settled_fiat = $this->_dec($settlement, 'requestedFiatAmount', null);
        } elseif ($state->terminal) {
            $state->settled_fiat = '0';
        }

        if (!empty($settlement)) {
            // Decimal strings throughout. These arrive as JSON numbers, and a
            // float round trip loses precision at 18 decimal places, so they
            // are stringified without arithmetic.
            $state->fiat_requested  = $this->_dec($settlement, 'requestedFiatAmount', '0');
            $state->expected_crypto = $this->_dec($settlement, 'expectedCryptoAmount', null);
            $state->received_crypto = $this->_dec($settlement, 'receivedCryptoAmount', null);
            $state->asset           = isset($settlement['asset'])   ? (string) $settlement['asset']   : null;
            $state->network         = isset($settlement['network']) ? (string) $settlement['network'] : null;

            if (isset($settlement['transactions']) && is_array($settlement['transactions'])) {
                foreach ($settlement['transactions'] as $t) {
                    if (is_array($t)) {
                        $state->transactions[] = $this->_map_tx($t);
                    }
                }
            }
        }

        // Paymento reports the fiat figure but not its currency in settlement.
        // The quote currency is ours anyway -- it is on our crypto_payment row
        // -- so leaving this empty is honest rather than inventing one.
        $state->fiat_currency = '';

        return $state;
    }

    public function capabilities()
    {
        return array(
            'name'                      => 'paymento',
            'confirmation_basis'        => Crypto_payment_state::BASIS_CHAIN_EVIDENCE,
            // Customers pick their own coin at Paymento's gateway; the API has
            // no field to constrain the offered set at create time.
            'supports_coin_restriction' => false,
            'quote_currencies'          => array('EUR', 'USD'),
        );
    }

    // ------------------------------------------------------------------
    // Callback plumbing
    // ------------------------------------------------------------------

    /**
     * Find the signature header despite three documented spellings.
     *
     * Canonicalises both sides: lowercase, underscores to hyphens, optional
     * leading "x-". That makes X-HMAC-SHA256-SIGNATURE, X-Hmac-Sha256-Signature
     * and HMAC_SHA256_SIGNATURE all the same name.
     *
     * @return string|null
     */
    private function _find_signature_header($headers)
    {
        if (!is_array($headers)) {
            return null;
        }

        foreach ($headers as $name => $value) {
            if ($this->_canon_header($name) === 'hmac-sha256-signature') {
                return is_array($value) ? reset($value) : (string) $value;
            }
        }
        return null;
    }

    private function _canon_header($name)
    {
        $n = strtolower(str_replace('_', '-', trim((string) $name)));
        if (strpos($n, 'x-') === 0) {
            $n = substr($n, 2);
        }
        return $n;
    }

    private function _first_key(array $arr, array $keys)
    {
        foreach ($keys as $k) {
            if (isset($arr[$k])) {
                return $arr[$k];
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Mapping
    // ------------------------------------------------------------------

    /**
     * Order status to our vocabulary. Accepts the integer the callback sends
     * and the string verify returns.
     *
     * Deliberately conservative: only Approve is CONFIRMED, and CONFIRMED is
     * still not sufficient to credit -- Crypto_payment_state::is_creditable()
     * also demands per-transaction chain evidence.
     */
    private function _map_status($raw)
    {
        if ($raw === null) {
            return Crypto_payment_state::UNKNOWN;
        }

        if (is_string($raw) && !preg_match('/^[0-9]+$/', $raw)) {
            switch (strtolower(trim($raw))) {
                case 'initialize':       return Crypto_payment_state::PENDING;
                case 'pending':          return Crypto_payment_state::PENDING;
                case 'partialpaid':      return Crypto_payment_state::PENDING;
                case 'waitingtoconfirm': return Crypto_payment_state::AWAITING_CONFIRMATION;
                case 'timeout':          return Crypto_payment_state::EXPIRED;
                case 'usercanceled':     return Crypto_payment_state::FAILED;
                case 'paid':             return Crypto_payment_state::AWAITING_CONFIRMATION;
                case 'approve':          return Crypto_payment_state::CONFIRMED;
                case 'reject':           return Crypto_payment_state::FAILED;
                case 'revert':           return Crypto_payment_state::REVERSED;
                default:                 return Crypto_payment_state::UNKNOWN;
            }
        }

        switch ((int) $raw) {
            case self::ST_INITIALIZE:
            case self::ST_PENDING:
                return Crypto_payment_state::PENDING;

            // PartialPaid is NOT a failure and NOT creditable. The tolerance
            // decision is settlement's job, on real amounts from settlement,
            // not a status code.
            case self::ST_PARTIAL_PAID:
                return Crypto_payment_state::PENDING;

            // "in mempool or block" -- explicitly includes mempool.
            case self::ST_WAITING_TO_CONFIRM:
                return Crypto_payment_state::AWAITING_CONFIRMATION;

            case self::ST_TIMEOUT:
                return Crypto_payment_state::EXPIRED;

            case self::ST_USER_CANCELED:
            case self::ST_REJECT:
                return Crypto_payment_state::FAILED;

            // Paid means the chain confirmed it, but our own verify is what
            // moves it to Approve. Seeing Paid from verify means the transition
            // has not happened; treat it as not-yet rather than creditable.
            case self::ST_PAID:
                return Crypto_payment_state::AWAITING_CONFIRMATION;

            case self::ST_APPROVE:
                return Crypto_payment_state::CONFIRMED;
        }

        // Includes 6. See note 6: not creditable, and not called a reversal
        // either, because no source says what it is.
        return Crypto_payment_state::UNKNOWN;
    }

    private function _map_tx(array $t)
    {
        $tx = new Crypto_chain_tx();

        $tx->tx_hash = isset($t['txHash']) ? (string) $t['txHash'] : null;
        $tx->amount  = $this->_dec($t, 'amount', '0');

        // confirmations is documented as null when height data is unavailable.
        // Null becomes 0, which fails the evidence test rather than passing it.
        $tx->confirmations = isset($t['confirmations']) && $t['confirmations'] !== null
            ? (int) $t['confirmations'] : 0;

        // 0 means "the processor did not tell us", which
        // has_confirmed_chain_evidence() treats as unknown, never as satisfied.
        $tx->required_confirmations = isset($t['requiredConfirmations']) && $t['requiredConfirmations'] !== null
            ? (int) $t['requiredConfirmations'] : 0;

        $tx->status = $this->_map_tx_status(isset($t['status']) ? $t['status'] : null);

        return $tx;
    }

    private function _map_tx_status($raw)
    {
        switch (strtolower(trim((string) $raw))) {
            case 'mempool':   return Crypto_chain_tx::MEMPOOL;
            case 'inblock':   return Crypto_chain_tx::IN_BLOCK;
            case 'completed': return Crypto_chain_tx::COMPLETED;
            case 'revert':    return Crypto_chain_tx::REVERTED;
            default:          return Crypto_chain_tx::PENDING;
        }
    }

    /**
     * A JSON number to a decimal string without going through float arithmetic.
     *
     * On-chain amounts run to 18 decimal places and accounts.balance is
     * decimal(20,5); neither survives a float round trip. json_decode has
     * already made these PHP floats, so the best available move is to render
     * them at full precision rather than compound the loss.
     */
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

    /**
     * Authenticated POST. Throws on anything that is not a decoded JSON object,
     * because "try again later" and "this payment is bad" must never be
     * confused -- Crypto_processor_error means the former, exclusively.
     */
    private function _post($path, array $payload)
    {
        $url  = self::API_BASE . $path;
        $json = json_encode($payload);

        if ($json === false) {
            throw new Crypto_processor_error('request_encode_failed');
        }

        if ($this->transport !== null) {
            $raw = call_user_func($this->transport, $url, $json, $this->api_key);
        } else {
            $raw = $this->_curl($url, $json);
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new Crypto_processor_error('response_not_json');
        }
        return $decoded;
    }

    private function _curl($url, $json)
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new Crypto_processor_error('curl_init_failed');
        }

        curl_setopt_array($ch, array(
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,

            // Non-negotiable on a money path: this call is the sole source of
            // amounts and state, so an unverified peer would let anyone who can
            // intercept DNS or routing mint balance.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,

            // No redirect following. A 302 to somewhere else would carry the
            // API key with it.
            CURLOPT_FOLLOWLOCATION => false,

            CURLOPT_HTTPHEADER     => array(
                'Content-Type: application/json',
                'Accept: application/json',
                // Header names are case-insensitive per RFC 7230, so the
                // Api-key / Api-Key disagreement between sources is moot.
                'Api-Key: ' . $this->api_key,
            ),
        ));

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
