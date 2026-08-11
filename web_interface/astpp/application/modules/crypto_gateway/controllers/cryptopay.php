<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- customer top-up flow.
 *
 * ---------------------------------------------------------------------------
 * The account comes from the session. There is no code path that reads one
 * from the request.
 * ---------------------------------------------------------------------------
 *
 * Not "we validate the submitted account id" -- there is no submitted account
 * id. A request cannot express whose balance to top up, so no amount of
 * tampering with one can redirect a payment, and no future edit can weaken a
 * check that does not exist. The identity is re-read from the database on every
 * request (matching application/modules/user/controllers/user.php:41-55), so a
 * session belonging to an account that has since been deleted or disabled stops
 * working immediately rather than at the next login.
 *
 * ASTPP has no global auth hook; every controller guards itself inline. This
 * one does the same, and adds the checks the credit path will apply later, so a
 * customer is told "your account type cannot be topped up this way" before
 * paying rather than after.
 *
 * ---------------------------------------------------------------------------
 * Prepaid only
 * ---------------------------------------------------------------------------
 *
 * posttoexternal must be 0. For a postpaid account a credit SUBTRACTS from
 * balance (which there means amount owed) and generate_invoice() is skipped
 * entirely (libraries/astpp/invoice.php:158-162), so there would be no invoice
 * and no PDF. Crypto_credit already refuses these; refusing here too means the
 * customer never reaches a payment page for a payment we would not credit.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Cryptopay extends MX_Controller
{
    /** How many times to re-roll the random offset against a collision. */
    const COLLISION_ATTEMPTS = 12;

    /** @var array The authenticated account, read from the database. */
    private $account = array();

    public function __construct()
    {
        parent::__construct();

        $this->load->helper('template_inheritance');
        $this->load->helper('form');
        $this->load->library('session');
        $this->load->database();

        require_once APPPATH . 'modules/crypto_gateway/libraries/Crypto_processor_factory.php';
        require_once APPPATH . 'modules/crypto_gateway/libraries/Crypto_quote.php';

        if ($this->session->userdata('user_login') == FALSE) {
            redirect(base_url() . 'login/login');
        }

        $sess = $this->session->userdata('accountinfo');
        if (!is_array($sess) || !isset($sess['id'])) {
            redirect(base_url() . 'login/login');
        }

        // Customer-facing by design, exactly like the pending list and its
        // Resume/Cancel actions (crypto_gateway::_customer_only): this flow moves
        // funds into the session account's OWN balance, which only a customer (0)
        // or provider (3) has. The top-up menu item is shown to customers only,
        // but the URL is otherwise reachable -- this controller loads no
        // astpp/form, so nothing else gates it -- and create() would happily open
        // a charge crediting an admin's own account. An admin who reaches it is
        // bounced, and told why, rather than shown a top-up form for an account
        // that cannot be topped up.
        $type = (int) $this->session->userdata('logintype');
        if ($type !== 0 && $type !== 3) {
            $this->session->set_flashdata('astpp_notification', gettext(
                'Crypto Top-Up is a customer-facing page for topping up an'
                . ' account balance. To review crypto payments as an admin,'
                . ' open Billing > Crypto Payments.'));
            redirect(base_url() . 'dashboard/');
        }

        // Re-read rather than trusting the session copy: status, deletion and
        // account type can all have changed since login, and this decides
        // whether money may move.
        $row = $this->db->get_where('accounts', array(
            'id'      => (int) $sess['id'],
            'deleted' => '0',
            'status'  => '0',
        ))->first_row('array');

        if (empty($row)) {
            $this->session->sess_destroy();
            redirect(base_url() . 'login/');
        }

        $this->account = $row;
    }

    /** The top-up form. */
    public function index()
    {
        $q = $this->_quoter();

        $this->load->view('view_crypto_topup', array(
            'account'   => $this->account,
            'minimum'   => $q->minimum(),
            'maximum'   => $q->maximum(),
            'enabled'   => $this->_processor_name() !== '',
            'prepaid'   => ((int) $this->account['posttoexternal'] === 0),
            'error'     => $this->_error_text($this->input->get('error')),
        ));
    }

    /**
     * Open a charge and send the customer to the processor.
     *
     * Everything that decides money is derived here from the session account
     * and the configured settings. The request contributes exactly one value:
     * the amount, which is validated against a narrow pattern and a floor.
     */
    public function create()
    {
        // A failed query must not become an HTML error page mid-flow, and must
        // not leave the customer wondering whether they have been charged.
        $this->db->db_debug = false;

        if ((int) $this->account['posttoexternal'] !== 0) {
            return $this->_fail('account_is_postpaid');
        }

        // A double-click is ONE intent, not two payments. Two identical EUR 5
        // rows landed in the same second on the live server (crypto_payment 16
        // and 17): each burned a pending slot and a unique quoted amount for a
        // top-up the customer meant once. So: per-account named lock, then
        // "same amount, OPEN, in the last 15 seconds" means THIS submission is
        // a duplicate -- send the customer to the top-up that already exists
        // instead of creating a sibling.
        //
        // The lock is what makes the check honest under a real double-click,
        // where both requests arrive before either has inserted: a bare
        // check-then-insert passes twice (PHP gives us no serialisation here
        // -- CI2 sessions are cookie-based and lock nothing). The second
        // request waits on the lock while the first inserts and opens the
        // charge, then sees the row WITH its redirect_url and lands on the
        // same processor invoice. If the wait exceeds the lock timeout (a
        // slow processor call), the check still runs -- it just may see the
        // row before its redirect_url exists, in which case the pending list
        // is the honest destination: the top-up IS there, with a resume link.
        $lock_name = 'astpp_cg_create_' . (int) $this->account['id'];
        $got    = $this->db->query('SELECT GET_LOCK(?, 10) AS l', array($lock_name));
        $locked = is_object($got) && (int) $got->row()->l === 1;

        $dup = $this->db->query(
            "SELECT redirect_url FROM crypto_payment"
            . " WHERE accountid = ? AND status = 'OPEN'"
            . ' AND requested_amount = CAST(? AS DECIMAL(20,5))'
            . ' AND created_at >= NOW() - INTERVAL 15 SECOND'
            . ' ORDER BY id DESC LIMIT 1',
            array((int) $this->account['id'], (string) $this->input->post('amount')));

        if (is_object($dup) && $dup->num_rows()) {
            $resume = (string) $dup->row()->redirect_url;
            if ($locked) {
                $this->db->query('SELECT RELEASE_LOCK(?)', array($lock_name));
            }
            redirect($resume !== '' ? $resume : base_url() . 'crypto_gateway/pending/');
            return;
        }

        // At most three concurrent OPEN top-ups per account. Each one holds a
        // unique quoted amount (a collision key), so unbounded clicking would
        // pollute the amount space; three covers any honest use. The customer
        // is not trapped behind the cap: every row that counts here is an OPEN
        // row the pending list shows with a Cancel button -- count_open_topups()
        // is the SAME query the list uses, so the number the customer is told
        // and the rows they can act on cannot disagree.
        $this->load->model('crypto_gateway_model');
        if ($this->crypto_gateway_model->count_open_topups((int) $this->account['id']) >= 3) {
            if ($locked) {
                $this->db->query('SELECT RELEASE_LOCK(?)', array($lock_name));
            }
            return $this->_fail('too_many_pending');
        }

        $name = $this->_processor_name();
        if ($name === '') {
            return $this->_fail('gateway_disabled');
        }

        $settings  = $this->_settings();
        $processor = Crypto_processor_factory::create($name, $settings);
        if ($processor === null) {
            return $this->_fail('gateway_disabled');
        }

        $quoter = $this->_quoter();

        // The lock is held THROUGH the processor call on purpose: the second
        // half of a double-click waits here and then finds the finished row,
        // redirect_url included, in the duplicate check above.
        try {
            $placed = $this->_place_charge($quoter, $processor, $name, $settings);
        } catch (Crypto_quote_error $e) {
            return $this->_fail($e->getMessage());
        } catch (Crypto_processor_error $e) {
            log_message('error', 'crypto_gateway: create_charge failed: ' . $e->getMessage());
            return $this->_fail('processor_unavailable');
        } catch (Exception $e) {
            log_message('error', 'crypto_gateway: top-up failed: ' . $e->getMessage());
            return $this->_fail('unexpected');
        } finally {
            if ($locked) {
                $this->db->query('SELECT RELEASE_LOCK(?)', array($lock_name));
            }
        }

        if ($placed === null) {
            return $this->_fail('could_not_allocate_amount');
        }

        redirect($placed['redirect_url']);
    }

    // ------------------------------------------------------------------

    /**
     * Reserve a unique quoted amount, then open the charge.
     *
     * Order matters. The crypto_payment row is written FIRST, and only then is
     * the processor contacted. The other order -- charge first, record second --
     * risks a customer paying against a charge we have no record of, which is
     * unrecoverable without manual work. But a row written before a call that
     * then FAILS must not be left OPEN: it never got a processor_ref, so it can
     * never be paid or resumed, and as OPEN it would hold a pending slot for the
     * full quote lifetime and count against the cap. So a failed create_charge
     * marks its row terminal FAILED immediately (below), releasing the slot and
     * recording the cause -- it does not wait for the reconciler to expire it.
     *
     * The uniqueness of the quoted amount is enforced by
     * crypto_payment.uq_payment_collision, not by looking first. Two customers
     * submitting at the same instant cannot both pass a check-then-insert.
     */
    private function _place_charge($quoter, $processor, $name, $settings)
    {
        $requested = (string) $this->input->post('amount');
        $currency  = $this->_quote_currency();

        for ($attempt = 0; $attempt < self::COLLISION_ATTEMPTS; $attempt++) {

            // Re-quoted each time: a fresh offset is the whole point of retrying.
            $q = $quoter->quote($requested, $name, $currency);

            $order_ref = $this->_order_ref();

            $ok = $this->db->query(
                'INSERT INTO crypto_payment
                   (accountid, reseller_id, processor, processor_ref, order_ref,
                    requested_amount, markup_amount, offset_amount, quoted_amount,
                    quote_currency, base_currency, account_currency,
                    status, collision_key, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
                array(
                    (int) $this->account['id'],
                    (int) $this->account['reseller_id'],
                    $name,
                    // No processor reference yet -- the processor has not been
                    // asked. Filled in below. Left distinct per order so the
                    // uq_payment_ref unique key cannot collide meanwhile.
                    'pending:' . $order_ref,
                    $order_ref,
                    $q['requested_amount'],
                    $q['markup_amount'],
                    $q['offset_amount'],
                    $q['quoted_amount'],
                    $currency,
                    $this->_base_currency(),
                    $currency,
                    'OPEN',
                    $q['collision_key'],
                ));

            if ($ok === false) {
                // Almost certainly the collision key. Re-roll and try again.
                continue;
            }

            $payment_id = (int) $this->db->insert_id();

            $req                    = new Crypto_charge_request();
            $req->order_ref         = $order_ref;
            $req->quoted_amount     = $q['quoted_amount'];
            $req->quote_currency    = $currency;
            $req->return_url        = base_url() . 'crypto_gateway/cryptopay/done';
            $req->ipn_url           = base_url() . 'crypto_gateway/cryptowebhook/' . $name;
            $req->email             = isset($this->account['email']) ? (string) $this->account['email'] : '';
            $req->processor_options = $this->_processor_options($settings);

            try {
                $opened = $processor->create_charge($req);
            } catch (Exception $e) {
                // The call failed AFTER the row was written. Mark it terminal
                // FAILED now -- release the collision key and free the pending
                // slot -- and record the REAL cause where an admin will see it.
                // log_message alone is useless here: on the real box
                // application/logs did not exist, so a 403 INVALID_API_KEY
                // vanished and the customer saw only "provider can't be
                // reached". review_reason surfaces it on the admin review queue.
                $this->db->query(
                    "UPDATE crypto_payment SET status = 'FAILED',"
                    . ' review_reason = ?, collision_key = NULL, updated_at = NOW()'
                    . " WHERE id = ? AND status = 'OPEN'",
                    array(substr('create_charge_failed: ' . $e->getMessage(), 0, 255),
                        $payment_id));
                throw $e;
            }

            $this->db->query(
                'UPDATE crypto_payment SET processor_ref = ?, redirect_url = ?,'
                . ' updated_at = NOW() WHERE id = ?',
                array((string) $opened['processor_ref'],
                    // Stored so an abandoned checkout can be resumed from the
                    // pending list instead of orphaning the quote.
                    substr((string) $opened['redirect_url'], 0, 512),
                    $payment_id));

            return array(
                'payment_id'   => $payment_id,
                'redirect_url' => $opened['redirect_url'],
                'quote'        => $q,
            );
        }

        // Every attempt collided. Refusing is correct: issuing a duplicate
        // amount would make two customers' payments indistinguishable to a
        // processor that matches by amount.
        log_message('error', 'crypto_gateway: could not allocate a unique amount after '
            . self::COLLISION_ATTEMPTS . ' attempts');
        return null;
    }

    /**
     * Sandbox-only pass-through.
     *
     * NOWPayments' sandbox takes a `case` parameter that drives a payment
     * through a scripted lifecycle without funds moving. It is the only way to
     * test settlement end to end without spending coin, and it must never be
     * reachable in a live deployment -- so it comes from a setting an operator
     * had to turn on, never from the request.
     */
    private function _processor_options($settings)
    {
        if (getenv('CRYPTO_GATEWAY_HARNESS') !== '1') {
            return array();
        }
        $case = getenv('CRYPTO_GATEWAY_SANDBOX_CASE');
        return ($case === false || $case === '') ? array() : array('case' => $case);
    }

    /** Landing page after the processor sends the customer back. Never trusted. */
    public function done()
    {
        // The return URL is a browser redirect the customer controls. It proves
        // nothing about payment, so it only ever shows a neutral message; the
        // balance moves on the authenticated webhook and nowhere else.
        $this->load->view('view_crypto_done', array('account' => $this->account));
    }

    // ------------------------------------------------------------------

    private function _settings()
    {
        $keys = array_merge(Crypto_processor_factory::setting_keys(), array(
            'crypto_markup_percent', 'crypto_min_topup', 'crypto_max_topup',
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

    private function _quoter()
    {
        $s = $this->_settings();

        return new Crypto_quote(array(
            'markup_percent' => $s['crypto_markup_percent'],
            'min_topup'      => $s['crypto_min_topup'] !== '' ? $s['crypto_min_topup'] : '5',
            'max_topup'      => $s['crypto_max_topup'],
        ));
    }

    private function _processor_name()
    {
        $s = $this->_settings();
        return Crypto_processor_factory::is_known($s['crypto_processor']) ? $s['crypto_processor'] : '';
    }

    private function _base_currency()
    {
        $q = $this->db->query("SELECT value FROM `system` WHERE name = 'base_currency'");
        return (is_object($q) && $q->num_rows()) ? (string) $q->row()->value : 'USD';
    }

    /** Prices are quoted in EUR by decision; the customer's own currency is separate. */
    private function _quote_currency()
    {
        return 'EUR';
    }

    /**
     * Our own reference, unique per attempt.
     *
     * random_bytes rather than a counter: order_ref is echoed back by the
     * processor and appears in URLs, so a guessable sequence would leak how many
     * top-ups exist and let someone probe for other customers' orders.
     */
    private function _order_ref()
    {
        return 'cg' . bin2hex(random_bytes(12));
    }

    private function _fail($reason)
    {
        redirect(base_url() . 'crypto_gateway/cryptopay/index?error=' . urlencode($reason));
    }

    private function _error_text($code)
    {
        $map = array(
            'amount_malformed'          => 'Enter an amount using digits and a decimal point, for example 25.00',
            'amount_below_minimum'      => 'That amount is below the minimum top-up.',
            'amount_above_maximum'      => 'That amount is above the maximum top-up.',
            'account_is_postpaid'       => 'This account is postpaid. Crypto top-up is available for prepaid accounts.',
            'gateway_disabled'          => 'Crypto top-up is not currently available.',
            'processor_unavailable'     => 'The payment provider could not be reached. Please try again shortly.',
            'could_not_allocate_amount' => 'Could not start a payment just now. Please try again.',
            'too_many_pending'          => 'You already have three pending top-ups. Resume or cancel one from the Crypto Pending page first.',
            'unexpected'                => 'Something went wrong starting the payment.',
        );

        $code = (string) $code;
        return isset($map[$code]) ? $map[$code] : '';
    }
}
