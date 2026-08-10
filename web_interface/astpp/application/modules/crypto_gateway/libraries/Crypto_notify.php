<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- admin notification for review-queue flags.
 *
 * A review screen nobody is told to open is not a control. When a payment is
 * flagged for manual review -- a second settlement against a credited
 * reference, or a terminal state that credited nothing -- the company address
 * is emailed.
 *
 * ---------------------------------------------------------------------------
 * Uses ASTPP's own mail path, not a parallel one.
 * ---------------------------------------------------------------------------
 *
 * ASTPP email is queue-based: producers INSERT a row into `mail_details` with
 * status = 1 and the BroadcastEmail cron (broadcastemail/broadcast_email)
 * delivers it over the SMTP settings in `system`. This queues the same way
 * signup.php does -- a direct mail_details insert -- because ASTPP's
 * mail_to_users() helper resolves the recipient from a customer account, and
 * this mail goes to STAFF, whose address is invoice_conf.emailaddress
 * (accountid 1, the platform owner). The body comes from the crypto_review_alert
 * row in default_templates.
 *
 * DELIVERY DEPENDS ON THE BroadcastEmail CRON RUNNING. If it is not enabled the
 * mail queues and is not sent -- the flag is still visible on the admin grid,
 * so a missed email degrades to "must open the screen", never to a lost signal.
 *
 * Notification is a DIGEST, driven by the reconciler each sweep: one email per
 * batch of newly-flagged rows, never one per row. review_notified_at is the
 * watermark that stops a row being emailed twice; reviewed_at clears it from
 * the queue entirely.
 *
 * Routine bookkeeping -- an expired quote, a customer cancellation -- is NOT a
 * review flag and is never emailed. Those set a status and an audit reason but
 * needs_review stays 0. Only genuine exceptions reach here.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Crypto_notify
{
    /** @var object */
    private $CI;

    public function __construct()
    {
        $this->CI =& get_instance();
    }

    /**
     * Queue one digest for every unnotified, unreviewed, flagged row.
     *
     * @return int rows notified (0 if none, or if notification is off)
     */
    public function notify_pending_reviews()
    {
        if (!$this->_enabled()) {
            return 0;
        }

        $q = $this->CI->db->query(
            'SELECT id, accountid, processor, processor_ref, requested_amount,'
            . ' status, review_reason FROM crypto_payment'
            . ' WHERE needs_review = 1 AND review_notified_at IS NULL'
            . ' AND reviewed_at IS NULL ORDER BY id ASC LIMIT 200');

        if (!is_object($q) || !$q->num_rows()) {
            return 0;
        }

        $rows = $q->result_array();

        $to = $this->_company_email();
        if ($to === '') {
            // No address to notify. Do NOT stamp review_notified_at: leave the
            // rows unnotified so a later run, once an address exists, still
            // sends. The flag remains visible on the grid regardless.
            log_message('error', 'crypto_gateway: ' . count($rows)
                . ' payment(s) need review but no company email is configured'
                . ' (invoice_conf.emailaddress, accountid 1)');
            return 0;
        }

        $queued = $this->_queue_email($to, $rows);
        if (!$queued) {
            return 0;
        }

        // Stamp the watermark only after the mail row is queued, so a failure
        // to queue does not silently swallow the batch.
        $ids = array();
        foreach ($rows as $r) {
            $ids[] = (int) $r['id'];
        }
        $this->CI->db->query(
            'UPDATE crypto_payment SET review_notified_at = NOW(), updated_at = NOW()'
            . ' WHERE id IN (' . implode(',', $ids) . ')');

        return count($rows);
    }

    /**
     * Queue one digest for webhook deliveries that failed verification since
     * the last digest.
     *
     * Written after the 2026-08 live incident: five consecutive real IPNs
     * rejected by a broken canonicalisation, money in the wallet, and NOTHING
     * told anyone. The health panel counted them, but a panel nobody is told
     * to open is not a control (same reasoning as the review digest above).
     * A wrong secret or a broken signature scheme must be loud within
     * minutes, not visible only to whoever goes looking hours later.
     *
     * The watermark is the `crypto_unverified_notify_watermark` system row
     * (last event id emailed), advanced only after the mail row is queued --
     * identical failure semantics to review_notified_at above. Events carry
     * no reviewed_at equivalent, which is why this is an id watermark and not
     * a per-row stamp: the event log is append-only and owned by the webhook.
     *
     * NOTHING FROM THE BODY GOES INTO THE MAIL. An unverified delivery is by
     * definition attacker-writable, so the digest carries only our own
     * bookkeeping: event id, processor slug (escaped -- it derives from the
     * request path), timestamps, and the body's sha256. Volume is bounded the
     * same way the endpoint itself is: the rate limiter caps event creation,
     * and this emails at most one digest per reconcile sweep.
     *
     * @return int events included in the digest (0 if none, or if off)
     */
    public function notify_unverified_events()
    {
        if (!$this->_enabled()) {
            return 0;
        }

        $last = $this->_unverified_watermark();

        $q = $this->CI->db->query(
            'SELECT id, processor, received_at, body_sha256'
            . ' FROM crypto_webhook_event'
            . " WHERE outcome = 'unverified' AND id > ?"
            . ' ORDER BY id ASC LIMIT 200', array($last));

        if (!is_object($q) || !$q->num_rows()) {
            return 0;
        }

        $rows = $q->result_array();

        $to = $this->_company_email();
        if ($to === '') {
            // Same rule as the review digest: do not advance the watermark,
            // so a later run, once an address exists, still tells the story.
            log_message('error', 'crypto_gateway: ' . count($rows)
                . ' webhook delivery(ies) failed signature verification but no'
                . ' company email is configured (invoice_conf.emailaddress, accountid 1)');
            return 0;
        }

        if (!$this->_queue_unverified_email($to, $rows)) {
            return 0;
        }

        $max = 0;
        foreach ($rows as $r) {
            $max = max($max, (int) $r['id']);
        }
        $this->_advance_unverified_watermark($max);

        return count($rows);
    }

    // ------------------------------------------------------------------

    private function _enabled()
    {
        $q = $this->CI->db->query(
            "SELECT value FROM `system` WHERE name = 'crypto_review_notify'");
        // Default ON: absence of the row must not silently disable alerting.
        if (!is_object($q) || !$q->num_rows()) {
            return true;
        }
        return trim((string) $q->row()->value) !== '0';
    }

    /** The company / platform-owner address ASTPP treats as staff. */
    private function _company_email()
    {
        $q = $this->CI->db->query(
            'SELECT emailaddress FROM invoice_conf WHERE accountid = 1 LIMIT 1');
        if (is_object($q) && $q->num_rows()) {
            $addr = trim((string) $q->row()->emailaddress);
            if ($addr !== '' && strpos($addr, '@') !== false) {
                return $addr;
            }
        }
        return '';
    }

    /**
     * Build the body from the default_templates row and INSERT a mail_details
     * row, status 1 (queued). Mirrors signup.php's direct-insert pattern.
     */
    private function _queue_email($to, array $rows)
    {
        $tpl = $this->CI->db->query(
            "SELECT subject, template FROM default_templates WHERE name = 'crypto_review_alert' LIMIT 1");

        if (is_object($tpl) && $tpl->num_rows()) {
            $subject = (string) $tpl->row()->subject;
            $body    = (string) $tpl->row()->template;
        } else {
            $subject = 'Crypto payments need review';
            $body    = '<p>#COUNT# crypto payment(s) need manual review.</p>#ROWS#';
        }

        $list = '<ul>';
        foreach ($rows as $r) {
            // review_reason and refs are our own values, but escape anyway --
            // this becomes HTML in an email.
            $list .= '<li>'
                . html_escape($r['processor']) . ' ref '
                . html_escape($r['processor_ref']) . ' &mdash; '
                . html_escape($r['status']) . ' &mdash; '
                . html_escape($r['review_reason'])
                . ' (account ' . (int) $r['accountid'] . ', requested '
                . html_escape($r['requested_amount']) . ')</li>';
        }
        $list .= '</ul>';

        $body = str_replace(array('#COUNT#', '#ROWS#'),
            array((string) count($rows), $list), $body);

        $this->CI->db->insert('mail_details', array(
            'from'        => $to,
            'to'          => $to,
            'subject'     => $subject,
            'body'        => $body,
            'accountid'   => 1,
            'status'      => 1,          // queued for BroadcastEmail
            'attachment'  => '',
            'reseller_id' => 0,
            'template'    => 'crypto_review_alert',
        ));

        return $this->CI->db->insert_id() ? true : false;
    }

    // ------------------------------------------------------------------
    // Unverified-delivery digest plumbing
    // ------------------------------------------------------------------

    private function _unverified_watermark()
    {
        $q = $this->CI->db->query(
            "SELECT value FROM `system` WHERE name = 'crypto_unverified_notify_watermark'");
        if (is_object($q) && $q->num_rows()) {
            return (int) $q->row()->value;
        }
        // Row absent (pre-1.0.1 database): everything is new. The digest is
        // capped at 200 rows, so a large backlog arrives as a bounded batch.
        return 0;
    }

    private function _advance_unverified_watermark($event_id)
    {
        $this->CI->db->query(
            "UPDATE `system` SET value = ? WHERE name = 'crypto_unverified_notify_watermark'"
            . ' AND CAST(value AS UNSIGNED) < ?',
            array((string) $event_id, (int) $event_id));

        if ($this->CI->db->affected_rows() > 0) {
            return;
        }
        // Absent (or concurrently equal) row: make sure one exists. The
        // upgrade SQL creates it, but the digest must not depend on that
        // having run.
        $q = $this->CI->db->query(
            "SELECT 1 FROM `system` WHERE name = 'crypto_unverified_notify_watermark'");
        if (!is_object($q) || !$q->num_rows()) {
            $this->CI->db->insert('system', array(
                'name'         => 'crypto_unverified_notify_watermark',
                'display_name' => 'Crypto Unverified Alert Watermark',
                'value'        => (string) $event_id,
                'field_type'   => 'default_system_input',
                'comment'      => 'Internal: id of the last crypto_webhook_event included in an unverified-delivery alert digest. Not user-editable.',
                'reseller_id'  => 0,
                'is_display'   => 1,
                'group_title'  => 'crypto_secrets',
                'sub_group'    => 'Crypto Gateway',
            ));
        }
    }

    private function _queue_unverified_email($to, array $rows)
    {
        $tpl = $this->CI->db->query(
            "SELECT subject, template FROM default_templates WHERE name = 'crypto_unverified_alert' LIMIT 1");

        if (is_object($tpl) && $tpl->num_rows()) {
            $subject = (string) $tpl->row()->subject;
            $body    = (string) $tpl->row()->template;
        } else {
            $subject = 'Crypto callbacks FAILED signature verification';
            $body    = '<p>#COUNT# webhook delivery(ies) failed signature verification.'
                . ' No payment is credited from an unverified callback, so if one of'
                . ' these was a real payment notification, its money will sit'
                . ' uncredited until this is resolved.</p>#ROWS#'
                . '<p>A wrong or rotated IPN secret and a processor-side format change'
                . ' both look exactly like this. Raw captures are in'
                . ' crypto_webhook_event. If the events are for NOWPayments, run'
                . ' tests/nowpayments_sig_lab.php --event=&lt;id&gt; on the server to'
                . ' see which canonicalisation, if any, matches.</p>';
        }

        // Only our own bookkeeping columns -- never the (unverified,
        // attacker-writable) body. The processor slug derives from the
        // request path, hence the escaping.
        $list = '<ul>';
        foreach ($rows as $r) {
            $list .= '<li>event ' . (int) $r['id'] . ' &mdash; '
                . html_escape($r['processor']) . ' &mdash; '
                . html_escape($r['received_at']) . ' &mdash; body sha256 '
                . html_escape(substr((string) $r['body_sha256'], 0, 16)) . '&hellip;</li>';
        }
        $list .= '</ul>';

        $body = str_replace(array('#COUNT#', '#ROWS#'),
            array((string) count($rows), $list), $body);

        $this->CI->db->insert('mail_details', array(
            'from'        => $to,
            'to'          => $to,
            'subject'     => $subject,
            'body'        => $body,
            'accountid'   => 1,
            'status'      => 1,          // queued for BroadcastEmail
            'attachment'  => '',
            'reseller_id' => 0,
            'template'    => 'crypto_unverified_alert',
        ));

        return $this->CI->db->insert_id() ? true : false;
    }
}
