<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- queries behind the two grids and their row actions.
 *
 * Action cells are built here as HTML because build_grid passes cell values
 * through unescaped (that is how stock grids render status badges) and the
 * core action-button builder only knows EDIT and DELETE.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Crypto_gateway_model extends CI_Model
{
    public function __construct()
    {
        parent::__construct();
    }

    /** Quote lifetime in minutes, mirroring the reconciler's expiry rule. */
    private function _lifetime_minutes()
    {
        $q = $this->db->query(
            "SELECT value FROM `system` WHERE name = 'crypto_quote_lifetime'");
        $v = (is_object($q) && $q->num_rows()) ? trim((string) $q->row()->value) : '';
        return preg_match('/^[1-9][0-9]{0,5}$/', $v) ? (int) $v : 2880;
    }

    // ------------------------------------------------------------------
    // Customer pending list. Account comes from the caller, which took it
    // from the session -- never from the request.
    // ------------------------------------------------------------------

    /**
     * How many top-ups currently hold a pending slot for this account.
     *
     * ONE definition of "pending", shared with the pending list below and with
     * the create() cap: a top-up is pending iff status = 'OPEN'. The bug this
     * closes: the cap counted OPEN rows while the list (no status filter) showed
     * a different set, so a customer was told "3 pending" against rows the list
     * did not show -- blocked with no way out. Both now read the same status, so
     * every row that counts against the cap is a row the customer sees and can
     * cancel. No build_search here: the cap is not the customer's filtered view.
     */
    public function count_open_topups($accountid)
    {
        $q = $this->db->query(
            "SELECT COUNT(*) AS c FROM crypto_payment WHERE accountid = ? AND status = 'OPEN'",
            array((int) $accountid));
        return (is_object($q) && $q->num_rows()) ? (int) $q->row()->c : 0;
    }

    public function get_pending_list($flag, $accountid, $start = '', $limit = '')
    {
        $this->db_model->build_search('pending_search');

        $mins = $this->_lifetime_minutes();

        if ($flag) {
            $this->db->select("crypto_payment.*,"
                . " crypto_payment.status AS display_status,"
                . " DATE_ADD(created_at, INTERVAL $mins MINUTE) AS expires_at,"
                . " CASE WHEN crypto_payment.status = 'OPEN' THEN CONCAT("
                . "   '<a class=\"btn btn-royelblue btn-sm\" title=\"Resume\" href=\"/crypto_gateway/pending_resume/', order_ref, '\">', 'Resume', '</a> ',"
                . "   '<a class=\"btn btn-line-danger btn-sm\" title=\"Cancel\" href=\"/crypto_gateway/pending_cancel/', order_ref, '\" onclick=\"return confirm(&quot;Cancel this top-up?&quot;)\">', 'Cancel', '</a>'"
                . " ) ELSE '' END AS manage", false);
        } else {
            $this->db->select('COUNT(*) AS count');
        }

        $this->db->from('crypto_payment');
        $this->db->where('accountid', (int) $accountid);
        // "Crypto Pending" shows exactly the pending set -- OPEN rows -- so it
        // agrees, row for row, with count_open_topups() and the create() cap. A
        // FAILED/EXPIRED/CANCELLED/CREDITED row is not pending and is not shown
        // here; those are terminal and no longer hold a slot.
        $this->db->where('crypto_payment.status', 'OPEN');

        if ($flag) {
            $this->db->order_by('crypto_payment.id', 'DESC');
            if ($limit !== '') {
                $this->db->limit($limit, $start);
            }
            return $this->db->get();
        }

        $q = $this->db->get();
        return (int) $q->row()->count;
    }

    /** One of MY payments, by our own order reference. */
    public function get_own_payment($accountid, $order_ref)
    {
        $q = $this->db->get_where('crypto_payment', array(
            'accountid' => (int) $accountid,
            'order_ref' => $order_ref,
        ));
        return (is_object($q) && $q->num_rows()) ? $q->row_array() : array();
    }

    /**
     * Cancel MY OPEN payment. The status filter in the WHERE is the guard:
     * a settled, expired or already-cancelled row matches nothing, so a stale
     * tab or a replayed link cannot un-settle anything. Releases the
     * collision key exactly the way expiry does.
     */
    public function cancel_own_payment($accountid, $order_ref)
    {
        $this->db->query(
            "UPDATE crypto_payment SET status = 'CANCELLED',"
            . " review_reason = 'cancelled_by_customer',"
            . " collision_key = NULL, updated_at = NOW()"
            . " WHERE accountid = ? AND order_ref = ? AND status = 'OPEN'",
            array((int) $accountid, $order_ref));

        return (int) $this->db->affected_rows() === 1;
    }

    // ------------------------------------------------------------------
    // Admin payments / review queue.
    // ------------------------------------------------------------------

    public function get_payments_list($flag, $start = '', $limit = '')
    {
        $search = $this->session->userdata('payments_search');
        if (is_array($search)) {
            if (!empty($search['status'])) {
                $this->db->where('crypto_payment.status', $search['status']);
            }
            if (!empty($search['needs_review'])) {
                $this->db->where('crypto_payment.review_reason IS NOT NULL', null, false);
                $this->db->where('crypto_payment.reviewed_at IS NULL', null, false);
            }
        }

        if ($flag) {
            // The two did-not-get-paid statuses say WHO concluded it, because
            // that is the fact an operator acts on. EXPIRED: our reconciler
            // timed the quote out -- the processor was never heard from at
            // all. CLOSED_UNPAID: the PROCESSOR reported a terminal state
            // that credits nothing (its own expiry, a failure, a refund --
            // review_reason names which). A live operator read the two as
            // interchangeable and had to ask; the grid now answers instead.
            $this->db->select("crypto_payment.*, accounts.number AS account_number,"
                . " CASE crypto_payment.status"
                . "   WHEN 'EXPIRED' THEN 'EXPIRED <small>(quote lapsed, processor never heard from)</small>'"
                . "   WHEN 'CLOSED_UNPAID' THEN 'CLOSED_UNPAID <small>(closed by processor, nothing creditable)</small>'"
                . "   ELSE crypto_payment.status END AS display_status,"
                . " CASE WHEN review_reason IS NULL THEN ''"
                . "      WHEN reviewed_at IS NOT NULL THEN CONCAT(review_reason, ' <span class=\"badge badge-success\">', reviewed_by, '</span>')"
                . "      ELSE CONCAT(review_reason, ' <span class=\"badge badge-warning\">NEEDS REVIEW</span>') END AS review_display,"
                . " CASE WHEN review_reason IS NOT NULL AND reviewed_at IS NULL THEN CONCAT("
                . "   '<a class=\"btn btn-royelblue btn-sm\" title=\"Mark reviewed\" href=\"/crypto_gateway/payments_review/', crypto_payment.id, '\">', 'Reviewed', '</a>'"
                . " ) ELSE '' END AS manage", false);
        } else {
            $this->db->select('COUNT(*) AS count');
        }

        $this->db->from('crypto_payment');
        $this->db->join('accounts', 'accounts.id = crypto_payment.accountid', 'left');

        if ($flag) {
            $this->db->order_by('crypto_payment.id', 'DESC');
            if ($limit !== '') {
                $this->db->limit($limit, $start);
            }
            return $this->db->get();
        }

        $q = $this->db->get();
        return (int) $q->row()->count;
    }

    /**
     * Who resolved it and when -- nothing else changes. Only rows that carry
     * an unreviewed flag match, so the action is idempotent and cannot stamp
     * a name onto a row that never needed eyes.
     */
    public function mark_reviewed($id, $who)
    {
        $this->db->query(
            'UPDATE crypto_payment SET reviewed_by = ?, reviewed_at = NOW(),'
            . ' updated_at = NOW()'
            . ' WHERE id = ? AND review_reason IS NOT NULL AND reviewed_at IS NULL',
            array(substr($who, 0, 64), (int) $id));

        return (int) $this->db->affected_rows() === 1;
    }
}
