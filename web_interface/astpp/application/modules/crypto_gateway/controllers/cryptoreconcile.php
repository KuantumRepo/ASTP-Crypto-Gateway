<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- the reconciler.
 *
 * The recovery path for every delivery this add-on deliberately drops: rate-
 * limited callbacks answered 200, deliveries lost in transit, processors that
 * gave up retrying. Two accepted designs depend on it (the constant webhook
 * response and the 200-on-rate-limit decision), which makes it the only
 * component that can credit WITHOUT an inbound delivery -- so it carries its
 * own failure discipline:
 *
 *   1. IT HAS NO CREDITING CODE. It fetches state and hands the row to
 *      Crypto_settlement -- the same object the webhook calls. One
 *      implementation of the money rule, one place to get idempotency right.
 *
 *   2. Overlapping runs do not overlap: a zero-timeout named lock makes the
 *      second run exit as 'busy'. And even if this lock were deleted, the
 *      ledger's UNIQUE constraint inside the shared settlement still makes
 *      double-crediting impossible -- the lock bounds wasted work and
 *      processor load, it is not what protects the money.
 *
 *   3. A webhook landing mid-reconcile for the same payment is the same race
 *      as two webhooks: both sides go through the one credit gate, one wins
 *      CREDITED, the other ALREADY_CREDITED. Tested as that specific race.
 *
 *   4. It cannot hammer a down processor: the sweep is bounded per run
 *      (crypto_reconcile_batch, default 25), rows rotate least-recently-tried
 *      first, and MAX_CONSECUTIVE_ERRORS transport failures abort the run --
 *      a dead processor costs three calls, not a call per open row.
 *
 *   5. Quote expiry: OPEN rows older than crypto_quote_lifetime minutes are
 *      marked EXPIRED and release their collision key. The row itself
 *      survives, so an expired-then-late payment still credits when its
 *      settlement finally arrives -- by webhook or by this sweep, which
 *      re-checks recently expired rows too. Expiry is bookkeeping, not
 *      knowledge.
 *
 * Invoked by ASTPP's cron (the 'Crypto Reconcile' cron_settings row hits
 * crypto_gateway/cryptoreconcile/run/<secret> via wget) or from the CLI. Over
 * HTTP it requires the shared secret the installer generated and embedded in
 * that cron URL, compared with hash_equals(); a shell caller (CLI) is trusted
 * without one. ASTPP's own cron endpoints are unauthenticated -- that is a
 * weakness of the platform, not a licence to inherit it here, where an
 * anonymous trigger would otherwise be a free way to drive outbound processor
 * API calls and read the sweep's counts.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Cryptoreconcile extends MX_Controller
{
    const LOCK_NAME = 'astpp_crypto_reconcile';

    /** Transport failures in a row before the run gives up on the processor. */
    const MAX_CONSECUTIVE_ERRORS = 3;

    /** How long an EXPIRED row keeps being re-checked by the sweep. */
    const EXPIRED_LOOKBACK_DAYS = 7;

    public function __construct()
    {
        parent::__construct();
        $this->load->database();

        // Same reason as the webhook: a failed query must not become an HTML
        // error page mid-sweep.
        $this->db->db_debug = false;

        require_once APPPATH . 'modules/crypto_gateway/libraries/Crypto_processor_factory.php';
        $this->load->library('crypto_settlement');
        $this->load->library('crypto_notify');
    }

    public function run($key = '')
    {
        $settings = $this->_settings();

        // HTTP callers must present the shared secret the installer generated
        // and wrote into the cron URL. A shell (CLI) already has full control of
        // the box, so it is trusted without one -- that is how the slice tests
        // and manual ops invoke it. "Every ASTPP cron endpoint is
        // unauthenticated" describes the platform's weakness; it is not a reason
        // to inherit it. Without this, an anonymous caller drives up to
        // crypto_reconcile_batch outbound processor API calls per hit -- a free
        // rate-limit-exhaustion and reconnaissance tool.
        if (php_sapi_name() !== 'cli') {
            $expected = (string) $settings['crypto_reconcile_secret'];
            // hash_equals is constant-time; a mismatch, or a secret that was
            // never generated, gets the same blank 404 as a path that does not
            // exist -- no oracle either way.
            if ($expected === '' || !hash_equals($expected, (string) $key)) {
                $this->output->set_status_header(404);
                return;
            }
        }

        $counts = array(
            'expired' => 0, 'attempted' => 0, 'credited' => 0,
            'already' => 0, 'closed' => 0, 'flagged' => 0, 'errors' => 0,
        );

        // Zero timeout: a second run does not wait, it leaves. Sweeps are
        // cheap to skip and expensive to stack.
        $lock = $this->db->query('SELECT GET_LOCK(?, 0) AS l', array(self::LOCK_NAME));
        if (!is_object($lock) || (int) $lock->row()->l !== 1) {
            $this->_emit('busy=1');
            return;
        }

        $notified   = 0;
        $unverified = 0;
        try {
            $counts['expired'] = $this->_expire_stale_quotes($settings);
            $this->_sweep($settings, $counts);

            // One digest per sweep, for rows flagged since the last one. Runs
            // inside the lock so two sweeps cannot both email the same batch.
            // Never one email per row.
            $notified = $this->crypto_notify->notify_pending_reviews();

            // Same cadence for deliveries that failed signature verification.
            // These have no payment row to flag (an unverified body is never
            // parsed into anything), so they get their own digest, keyed on
            // the event log. This alert is WHY the reconcile cron now ships
            // enabled: five real IPNs failed verification on the first live
            // payment and nothing said a word until a human went looking.
            $unverified = $this->crypto_notify->notify_unverified_events();
        } catch (Exception $e) {
            log_message('error', 'crypto_gateway: reconcile aborted: ' . $e->getMessage());
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', array(self::LOCK_NAME));
        }

        $this->_emit('busy=0 notified=' . $notified
            . ' unverified_alerted=' . $unverified
            . ' expired=' . $counts['expired']
            . ' attempted=' . $counts['attempted']
            . ' credited=' . $counts['credited']
            . ' already=' . $counts['already']
            . ' closed=' . $counts['closed']
            . ' flagged=' . $counts['flagged']
            . ' errors=' . $counts['errors']);
    }

    // ------------------------------------------------------------------

    /**
     * Expire OPEN quotes past their lifetime, releasing their collision keys.
     *
     * The default lifetime is deliberately LONGER than the processors' own
     * payment windows (48h against NOWPayments' 24h invoice window). Releasing
     * the key earlier would reintroduce the exact ambiguity it exists to
     * prevent: on account-based chains Paymento matches payments to invoices
     * BY AMOUNT, so a new invoice reusing the amount of an old one that is
     * still payable at the processor could receive the old invoice's money.
     * The key must outlive the processor's willingness to accept payment.
     */
    private function _expire_stale_quotes($settings)
    {
        $minutes = isset($settings['crypto_quote_lifetime'])
            && preg_match('/^[1-9][0-9]{0,5}$/', trim((string) $settings['crypto_quote_lifetime']))
            ? (int) $settings['crypto_quote_lifetime'] : 2880;

        $this->db->query(
            "UPDATE crypto_payment SET status = 'EXPIRED',"
            . " review_reason = 'quote_expired', collision_key = NULL,"
            . ' updated_at = NOW()'
            . " WHERE status = 'OPEN' AND created_at < NOW() - INTERVAL ? MINUTE",
            array($minutes));

        return (int) $this->db->affected_rows();
    }

    private function _sweep($settings, &$counts)
    {
        $batch = isset($settings['crypto_reconcile_batch'])
            && preg_match('/^[1-9][0-9]{0,3}$/', trim((string) $settings['crypto_reconcile_batch']))
            ? (int) $settings['crypto_reconcile_batch'] : 25;

        // Least-recently-tried first: touching updated_at on every attempt
        // rotates the batch, so a row that errors does not pin the sweep to
        // itself and starve the rest.
        $q = $this->db->query(
            'SELECT id, accountid, processor, processor_ref, requested_amount,'
            . ' status, settled_ref FROM crypto_payment'
            . " WHERE status = 'OPEN'"
            . "    OR (status = 'EXPIRED' AND updated_at > NOW() - INTERVAL "
            . self::EXPIRED_LOOKBACK_DAYS . ' DAY)'
            . ' ORDER BY updated_at ASC LIMIT ' . $batch);

        if (!is_object($q)) {
            return;
        }

        $consecutive_errors = 0;

        foreach ($q->result_array() as $row) {
            $this->db->query(
                'UPDATE crypto_payment SET updated_at = NOW() WHERE id = ?',
                array((int) $row['id']));

            $processor = Crypto_processor_factory::create($row['processor'], $settings);
            if ($processor === null) {
                continue;
            }

            $counts['attempted']++;

            try {
                // The creation-time reference is the only handle the
                // reconciler holds -- there was no delivery to learn a
                // narrower one from. For NOWPayments rows still awaiting
                // their first callback this fetch 404s (the payment id does
                // not exist yet), which lands in the error path below and is
                // the honest outcome: nothing to reconcile yet.
                $state = $processor->fetch_state((string) $row['processor_ref']);
                $consecutive_errors = 0;
            } catch (Crypto_processor_error $e) {
                $counts['errors']++;
                $consecutive_errors++;
                if ($consecutive_errors >= self::MAX_CONSECUTIVE_ERRORS) {
                    log_message('error', 'crypto_gateway: reconcile stopping after '
                        . $consecutive_errors . ' consecutive transport errors: '
                        . $e->getMessage());
                    return;
                }
                continue;
            }

            $s = $this->crypto_settlement->settle(
                $row, $state, $row['processor'], (string) $row['processor_ref'], $settings);

            if ($s['outcome'] === 'credited') {
                $counts['credited']++;
            } elseif ($s['outcome'] === 'already_credited') {
                $counts['already']++;
            } elseif ($s['outcome'] === 'second_settlement') {
                $counts['flagged']++;
            } elseif (!empty($s['closed'])) {
                $counts['closed']++;
            }
        }
    }

    private function _settings()
    {
        $keys = array_merge(Crypto_processor_factory::setting_keys(), array(
            'crypto_reconcile_batch', 'crypto_quote_lifetime', 'crypto_reconcile_secret',
        ));

        $out = array();
        foreach ($keys as $k) {
            $out[$k] = '';
        }

        $q = $this->db->query(
            'SELECT name, value FROM `system` WHERE name IN ('
            . implode(',', array_fill(0, count($keys), '?')) . ')', $keys);

        if (is_object($q)) {
            foreach ($q->result_array() as $r) {
                $out[$r['name']] = $r['value'];
            }
        }
        return $out;
    }

    /** One parseable line, for the cron log and the tests alike. */
    private function _emit($line)
    {
        echo 'reconcile: ' . $line . "\n";
    }
}
