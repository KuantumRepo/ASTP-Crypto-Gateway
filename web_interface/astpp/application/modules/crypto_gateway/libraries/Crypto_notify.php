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
}
