<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- inbound webhook endpoint.
 *
 * ---------------------------------------------------------------------------
 * The response is a constant. That is the whole design.
 * ---------------------------------------------------------------------------
 *
 * Every request to this controller produces byte-identical output: status 200,
 * the same four headers, an empty body. Good signature, forged signature,
 * absent signature, unknown sub-path, unknown payment, rate-limited flood,
 * internal exception -- all identical. An attacker holding a candidate secret
 * learns nothing by sending it, because a correct guess looks exactly like a
 * wrong one.
 *
 * This is why _remap() exists rather than named methods. CodeIgniter answers a
 * call to a method that does not exist with show_404(), which emits a styled
 * HTML page under a 404 status -- instantly distinguishable from a real
 * delivery. _remap() intercepts every sub-path under this controller before
 * routing can decide anything is missing.
 *
 * Consequences accepted deliberately:
 *
 *   - A rate-limited delivery is answered 200, so the processor treats it as
 *     accepted and stops retrying. Returning 429 would leak the limiter's
 *     existence and let an attacker map the threshold. The delivery is
 *     recoverable regardless: a webhook body is only a signal that something
 *     changed, and the authoritative state always comes from fetch_state(), so
 *     a reconciliation pass re-derives anything a dropped delivery would have
 *     told us. The limit is set far above any processor's retry behaviour.
 *
 *   - We never tell the processor a delivery failed, so we can never ask it to
 *     retry. Same reasoning: reconciliation, not redelivery, is the recovery
 *     mechanism.
 *
 * ---------------------------------------------------------------------------
 * Ordering
 * ---------------------------------------------------------------------------
 *
 * The rate limit is checked before the add-on opens a database connection,
 * before any payment is looked up, and before the processor is contacted. It
 * has to be: the endpoint is unauthenticated, so anything done ahead of the
 * limiter is work an anonymous packet can compel.
 *
 * It is NOT true that no query whatsoever has run by then. ASTPP's pre_system
 * hook (application/hooks/router.php:6-50) queries invoice_conf on every HTTP
 * request, and addons and domains on some, before any controller is
 * constructed. That is core behaviour and out of this add-on's reach. What is
 * in reach, and what the tests assert, is that the add-on itself performs zero
 * queries and zero processor calls before the limiter has passed the request.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Cryptowebhook extends MX_Controller
{
    /** Stages. Recorded for tests, never sent. */
    const STAGE_ENTERED        = 'entered';
    const STAGE_RATELIMITED    = 'ratelimited';
    const STAGE_NO_PROCESSOR   = 'no_processor';
    const STAGE_UNVERIFIED     = 'unverified';
    const STAGE_NO_PAYMENT     = 'no_payment';
    const STAGE_NOT_CREDITABLE = 'not_creditable';
    const STAGE_CREDIT_DONE    = 'credit_done';
    const STAGE_EXCEPTION      = 'exception';

    /** @var string */
    private $stage = self::STAGE_ENTERED;

    /** @var int Queries this add-on has issued. Excludes the core router hook. */
    private $db_queries = 0;

    /** @var int Times the processor was contacted. */
    private $fetch_state_calls = 0;

    /** @var array Extra facts for the probe file. */
    private $probe = array();

    /**
     * The captured-delivery row id, held on the instance so the _remap()
     * exception handler can mark it 'exception'. An errored delivery must be
     * countable -- a spike of them is a signal, and a signal only visible in
     * the web-server error log is one nobody watches.
     *
     * @var int|null
     */
    private $event_id = null;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Every sub-path under this controller lands here, including ones naming a
     * method that does not exist.
     *
     * @param string $method
     * @param array  $params
     */
    public function _remap($method = '', $params = array())
    {
        try {
            $this->_handle($method, $params);
        } catch (Exception $e) {
            // An exception must not change what the caller sees.
            $this->stage = self::STAGE_EXCEPTION;
            $this->probe['exception'] = $e->getMessage();
            log_message('error', 'crypto_gateway: webhook exception: ' . $e->getMessage());

            // Record it on the captured row so it is countable. Best effort:
            // if the DB is what failed, this simply does not land, and the row
            // stays at whatever outcome it held.
            if ($this->event_id !== null) {
                try {
                    $this->_finish_event($this->event_id, array('outcome' => 'exception'));
                } catch (Exception $ignored) {
                }
            }
        }

        $this->_respond_and_exit();
    }

    // ------------------------------------------------------------------

    private function _handle($method, $params)
    {
        // 1. Read the request. No database, no processor, no parsing.
        $raw_body = $this->_raw_body();
        $headers  = $this->_headers();

        $this->probe['method']   = (string) $method;
        $this->probe['body_len'] = strlen($raw_body);

        // 2. Rate limit. Nothing above this line touches the add-on's data.
        if (!$this->_rate_limiter()->allow($this->_client_key())) {
            $this->stage = self::STAGE_RATELIMITED;
            return;
        }

        // 3. Only now may we touch the database.
        $this->load->database();

        // A failed query must never become an HTML error page. CodeIgniter with
        // db_debug TRUE echoes one and calls exit() (DB_driver.php:301-336),
        // which would both break the constant response and reveal, by its very
        // difference, which requests got far enough to run a query. Forced off
        // for the rest of the request; we exit() at the end, so there is nothing
        // to restore it for.
        $this->db->db_debug = false;

        $settings  = $this->_settings();
        $processor = $this->_processor($settings);
        $name      = $this->_processor_name($settings);

        // 4. Record the delivery BEFORE authenticating it.
        //
        //    This ordering is the entire point of the table. The first callback
        //    from a new processor is the one most likely to fail verification --
        //    Paymento's documentation gives three different spellings of the
        //    signature header name, so the name has to be read off a real
        //    delivery rather than guessed. If capture happened after
        //    verification, that first delivery would be discarded unrecorded and
        //    the on-chain payment that produced it would be spent for nothing.
        //
        //    It sits after the rate limiter for the same reason every other
        //    lookup does: an unauthenticated request must not be able to compel
        //    an unbounded number of writes.
        $event_id = $this->_capture_event($raw_body, $headers, $method, $name);
        $this->event_id = $event_id;

        if ($processor === null) {
            $this->stage = self::STAGE_NO_PROCESSOR;
            $this->_finish_event($event_id, array('outcome' => self::STAGE_NO_PROCESSOR));
            return;
        }

        // 4. Authenticate. The adapter owns the scheme and the comparison.
        //    Nothing from the body is trusted before this returns ok.
        $v = $processor->verify_callback($raw_body, $headers);
        if (!is_array($v) || empty($v['ok']) || !isset($v['processor_ref']) || $v['processor_ref'] === null) {
            $this->stage = self::STAGE_UNVERIFIED;
            $this->_finish_event($event_id, array('outcome' => self::STAGE_UNVERIFIED));
            return;
        }

        $ref = (string) $v['processor_ref'];

        // The payment-level handle this delivery is about. Same as $ref unless
        // the adapter says otherwise (NOWPayments: invoice id vs payment id).
        // Used for the fetch and for redelivery-vs-new-settlement, never as
        // the idempotency key.
        $fetch_ref = isset($v['fetch_ref']) && $v['fetch_ref'] !== null && $v['fetch_ref'] !== ''
            ? (string) $v['fetch_ref'] : $ref;
        $this->_finish_event($event_id, array('verified' => 1, 'processor_ref' => $ref));

        // 5. The payment record is the ONLY source of the account to credit.
        //
        //    The body is authenticated, not authoritative. A signed body still
        //    only describes a payment; it does not get to nominate whose
        //    balance moves. That binding was fixed when the charge was opened,
        //    and it is read from crypto_payment here. Any accountid in the body
        //    is never read -- there is no code path that looks at one.
        $payment = $this->_find_payment($name, $ref);
        if ($payment === null) {
            $this->stage = self::STAGE_NO_PAYMENT;
            $this->_finish_event($event_id, array('outcome' => self::STAGE_NO_PAYMENT));
            return;
        }

        $this->_finish_event($event_id, array('crypto_payment_id' => (int) $payment['id']));

        $this->probe['payment_accountid'] = (int) $payment['accountid'];
        $this->probe['processor_ref']     = $ref;

        // 6. Authoritative state, server to server. Never the body.
        $this->fetch_state_calls++;
        $state = $processor->fetch_state($fetch_ref);
        // 7. Settle. One implementation, shared with the reconciler -- the
        //    webhook decides nothing about money beyond having fetched the
        //    state; Crypto_settlement is where "credit what settled, once,
        //    when terminal" lives, and the exactly-once guarantee under any
        //    concurrency (webhook vs webhook, webhook vs reconciler) is the
        //    ledger's UNIQUE constraint inside it.
        $this->load->library('crypto_settlement');

        $s = $this->crypto_settlement->settle($payment, $state, $name, $fetch_ref, $settings);

        $this->probe['proven_basis'] = $s['basis'];

        if ($s['outcome'] === 'not_creditable') {
            $this->stage = self::STAGE_NOT_CREDITABLE;
            $this->_finish_event($event_id, array('outcome' => self::STAGE_NOT_CREDITABLE));
            return;
        }

        $this->stage = self::STAGE_CREDIT_DONE;
        $this->probe['credit_outcome']   = strtoupper($s['outcome'] === 'second_settlement'
            ? 'already_credited' : $s['outcome']);
        $this->probe['credit_detail']    = $s['detail'];
        $this->probe['credited_amount']  = $s['credited_amount'];
        $this->probe['overpaid_amount']  = $s['overpaid_amount'];
        $this->probe['shortfall_amount'] = $s['shortfall_amount'];
        if ($s['outcome'] === 'second_settlement') {
            $this->probe['second_settlement'] = $fetch_ref;
        }

        $this->_finish_event($event_id, array('outcome' => $s['outcome'] === 'credited'
            ? 'CREDITED' : ($s['outcome'] === 'already_credited'
                ? 'ALREADY_CREDITED' : $s['outcome'])));
    }

    // ------------------------------------------------------------------
    // Delivery capture.
    // ------------------------------------------------------------------

    /**
     * Record the delivery exactly as it arrived.
     *
     * The body is stored in a MEDIUMBLOB, byte for byte. It is the thing the
     * signature is computed over, so a charset conversion on the way into the
     * database would make the stored copy useless for reproducing a
     * verification failure -- which is the main thing anyone will ever want it
     * for.
     *
     * Every header is stored, not a chosen few. The header carrying the
     * signature is exactly what is unknown before the first real delivery.
     *
     * Never throws, never affects the response: a diagnostic record failing to
     * write must not stop a payment being credited.
     *
     * @return int|null Row id, or NULL if the insert did not land.
     */
    private function _capture_event($raw_body, $headers, $method, $processor_name)
    {
        // Bounded so an attacker cannot use a huge body to fill the disk. The
        // hash and the true length are recorded either way, so a truncated row
        // still proves what arrived.
        $max       = 65536;
        $truncated = strlen($raw_body) > $max;
        $stored    = $truncated ? substr($raw_body, 0, $max) : $raw_body;

        // JSON_INVALID_UTF8_SUBSTITUTE: header values are attacker-controlled
        // bytes and need not be valid UTF-8. Without it json_encode returns
        // FALSE and the headers -- the point of the exercise -- are lost.
        $headers_json = json_encode($headers, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($headers_json === false) {
            $headers_json = '{}';
        }

        // Best-effort guess, for diagnostics only. Verification never consults
        // this: the adapter decides which header it trusts.
        $sig_name  = null;
        $sig_value = null;
        foreach ($headers as $k => $val) {
            // "sig", not "sign". NOWPayments sends x-nowpayments-SIG, which the
            // narrower pattern missed entirely -- so a delivery whose signature
            // the adapter had just verified was recorded with a NULL signature
            // header name, and the stored row could not be used to reproduce
            // the verification. Found by reading a real captured delivery.
            if (preg_match('/sig|hmac|hash|digest/i', $k)) {
                $sig_name  = substr($k, 0, 64);
                $sig_value = substr((string) $val, 0, 255);
                break;
            }
        }

        $this->_query(
            'INSERT INTO crypto_webhook_event'
            . ' (received_at, processor, remote_addr, request_method, request_uri,'
            . '  sub_path, headers_json, raw_body, body_bytes, body_truncated,'
            . '  body_sha256, signature_header_name, signature_value, outcome)'
            . ' VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            array(
                substr((string) $processor_name, 0, 32),
                substr($this->_client_key(), 0, 45),
                substr(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '', 0, 10),
                substr(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', 0, 255),
                substr((string) $method, 0, 128),
                $headers_json,
                $stored,
                strlen($raw_body),
                $truncated ? 1 : 0,
                hash('sha256', $raw_body),
                $sig_name,
                $sig_value,
                'received',
            ));

        $id = $this->db->insert_id();
        return $id ? (int) $id : null;
    }

    /** Fill in what we learned. Silent on failure, for the same reason. */
    private function _finish_event($event_id, array $fields)
    {
        if ($event_id === null || empty($fields)) {
            return;
        }

        $allowed = array('verified', 'outcome', 'processor_ref', 'crypto_payment_id');
        $set     = array();
        $bind    = array();

        foreach ($allowed as $col) {
            if (array_key_exists($col, $fields)) {
                $set[]  = $col . ' = ?';
                $bind[] = $fields[$col];
            }
        }
        if (empty($set)) {
            return;
        }

        $bind[] = $event_id;
        $this->_query('UPDATE crypto_webhook_event SET ' . implode(', ', $set) . ' WHERE id = ?', $bind);
    }

    // ------------------------------------------------------------------
    // Request reading.
    // ------------------------------------------------------------------

    /** Unmodified request bytes. The signature is over these, not over a parse of them. */
    private function _raw_body()
    {
        $raw = file_get_contents('php://input');
        return $raw === false ? '' : $raw;
    }

    /** Header name => value, names lowercased, as Crypto_processor specifies. */
    private function _headers()
    {
        $out = array();

        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $k => $v) {
                $out[strtolower($k)] = $v;
            }
            return $out;
        }

        foreach ($_SERVER as $k => $v) {
            if (strpos($k, 'HTTP_') === 0) {
                $out[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            }
        }
        return $out;
    }

    /**
     * Rate-limit identity.
     *
     * REMOTE_ADDR only. X-Forwarded-For is attacker-controlled on an endpoint
     * with no authentication in front of it, so keying on it would let one
     * source spend everyone else's budget while evading its own.
     */
    private function _client_key()
    {
        return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
    }

    /**
     * The limiter is configured from the environment, not from the database.
     *
     * Reading its own limits from a table would mean a query before the limit
     * is applied, which is the exact cost the limiter exists to prevent. The
     * signing secret is the credential that has to be rotatable at runtime, and
     * that lives in the database -- read after this check has passed.
     */
    private function _rate_limiter()
    {
        $params = array();

        $limit = getenv('CRYPTO_GATEWAY_RATE_LIMIT');
        if ($limit !== false && $limit !== '') {
            $params['limit'] = (int) $limit;
        }
        $window = getenv('CRYPTO_GATEWAY_RATE_WINDOW');
        if ($window !== false && $window !== '') {
            $params['window'] = (int) $window;
        }
        $dir = getenv('CRYPTO_GATEWAY_RATE_DIR');
        if ($dir !== false && $dir !== '') {
            $params['dir'] = $dir;
        }

        require_once APPPATH . 'modules/crypto_gateway/libraries/Crypto_ratelimit.php';
        return new Crypto_ratelimit($params);
    }

    // ------------------------------------------------------------------
    // Data.
    // ------------------------------------------------------------------

    /** Every add-on query goes through here so the tests can count them. */
    private function _query($sql, $bind = array())
    {
        $this->db_queries++;
        return $this->db->query($sql, $bind);
    }

    /**
     * Settings live in ASTPP's own `system` table, so an operator rotates the
     * signing secret from admin with no code deployment.
     *
     * `system` is backticked: it is a reserved word in MySQL 8.
     */
    private function _settings()
    {
        require_once APPPATH . 'modules/crypto_gateway/libraries/Crypto_processor_factory.php';

        $keys = Crypto_processor_factory::setting_keys();
        $out  = array();

        $q = $this->_query(
            'SELECT name, value FROM `system` WHERE name IN ('
            . implode(',', array_fill(0, count($keys), '?')) . ')',
            $keys);

        if (is_object($q)) {
            foreach ($q->result_array() as $r) {
                $out[$r['name']] = $r['value'];
            }
        }
        return $out;
    }

    private function _processor_name($settings)
    {
        return isset($settings['crypto_processor']) && $settings['crypto_processor'] !== ''
            ? (string) $settings['crypto_processor']
            : '';
    }

    /**
     * Build the configured adapter.
     *
     * This used to be a switch, which meant adding a processor was an edit to
     * this controller -- exactly what the abstraction is supposed to prevent.
     * Registration now lives in Crypto_processor_factory, next to the classes
     * it names, and nothing here changes when an adapter is added.
     */
    private function _processor($settings)
    {
        require_once APPPATH . 'modules/crypto_gateway/libraries/Crypto_processor_factory.php';

        return Crypto_processor_factory::create($this->_processor_name($settings), $settings);
    }

    private function _find_payment($processor, $ref)
    {
        $q = $this->_query(
            'SELECT id, accountid, processor_ref, requested_amount, status, settled_ref'
            . ' FROM crypto_payment WHERE processor = ? AND processor_ref = ?',
            array($processor, $ref));

        if (!is_object($q) || !$q->num_rows()) {
            return null;
        }
        return $q->row_array();
    }

    // ------------------------------------------------------------------
    // The constant response.
    // ------------------------------------------------------------------

    private function _respond_and_exit()
    {
        $this->_write_probe();

        // Discard everything buffered before us.
        //
        // ASTPP's bootstrap emits stray bytes before any controller exists:
        // application/hooks/router.php ends with a newline AFTER its closing
        // tag, and several application/config files do the same. Those bytes
        // would otherwise become this endpoint's body. They are core files, so
        // the add-on cannot fix them at source and has to clean up instead.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (headers_sent()) {
            // Only reachable when output_buffering is off, in which case those
            // stray bytes have already gone to the client and the default
            // headers are already committed -- so the constant-response
            // guarantee is broken and cannot be recovered from here. Loud in
            // the log rather than silently degraded. See docker/crypto-gateway.ini.
            log_message('error', 'crypto_gateway: headers already sent when answering webhook; '
                . 'output_buffering must be enabled or the response is not constant');
            exit(0);
        }

        // Drop everything PHP or the SAPI has queued, X-Powered-By included, so
        // the header set is exactly what is listed below and nothing else can
        // vary between outcomes.
        header_remove();

        header('HTTP/1.1 200 OK', true, 200);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Length: 0');
        header('Cache-Control: no-store');

        // exit() rather than return: CodeIgniter's output class would otherwise
        // append the profiler or a rendered view and break the invariant.
        exit(0);
    }

    /**
     * Out-of-band test instrumentation.
     *
     * Writes to a file named by the environment, never to the response, so
     * observing the internals cannot perturb the thing under test. Inert unless
     * CRYPTO_GATEWAY_HARNESS=1.
     */
    private function _write_probe()
    {
        if (getenv('CRYPTO_GATEWAY_HARNESS') !== '1') {
            return;
        }
        $path = getenv('CRYPTO_GATEWAY_PROBE');
        if ($path === false || $path === '') {
            return;
        }

        $data = array_merge($this->probe, array(
            'stage'             => $this->stage,
            'db_queries'        => $this->db_queries,
            'fetch_state_calls' => $this->fetch_state_calls,
        ));

        @file_put_contents($path, json_encode($data) . "\n", FILE_APPEND | LOCK_EX);
    }
}
