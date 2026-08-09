<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- the credit gate.
 *
 * This is the only place the add-on moves money. Everything else decides
 * WHETHER and HOW MUCH; this decides EXACTLY ONCE.
 *
 * ---------------------------------------------------------------------------
 * Why this is shaped the way it is. Read before "simplifying".
 * ---------------------------------------------------------------------------
 *
 * 1. CodeIgniter 2.1 never throws on a failed query.
 *    system/database/DB_driver.php:301-336 has exactly two outcomes:
 *      - db_debug TRUE  -> trans_complete() then display_error(), which echoes
 *                          an HTML page and calls exit() (DB_driver.php:1188).
 *      - db_debug FALSE -> sets _trans_status = FALSE, returns FALSE, and
 *                          execution simply continues.
 *    A try/catch around $this->db->insert() is dead code. Under db_debug FALSE
 *    a duplicate-key insert would fall straight through into the credit call
 *    and double-credit.
 *
 * 2. trans_commit() commits unconditionally. Only trans_complete() consults
 *    _trans_status (DB_driver.php:537-551). So trans_begin()/trans_commit()
 *    would happily commit a transaction in which a query had already failed.
 *    We use trans_begin() and check trans_status() ourselves before commit.
 *
 * 3. Therefore the gate is INSERT IGNORE + affected_rows(). Under IGNORE a
 *    duplicate key is a warning rather than an error, so no error path is
 *    taken at all and the value of db_debug cannot change the outcome. The
 *    uniqueness is enforced by InnoDB via crypto_credit_ledger.uq_credit_once,
 *    not by any read-then-decide logic in PHP: there is no window between
 *    check and act because there is no check.
 *
 * 4. INSERT IGNORE also downgrades non-duplicate errors (truncation, NOT NULL,
 *    bad datatype) to warnings, which would look identical to "already
 *    credited" and silently skip a legitimate credit. The confirming SELECT on
 *    the zero-row branch closes that: row present means a real duplicate, row
 *    absent means something else failed and we must not credit.
 *
 * 5. db_debug is forced FALSE for the duration of this call and restored
 *    afterwards. Without that, any failed query anywhere in the ASTPP credit
 *    chain exits mid-request and the webhook never sends its response. We log
 *    our own failures, so nothing is lost by suppressing the error page.
 *
 * 6. Because db_debug is off, every insert inside add_payments_transcation()
 *    fails SILENTLY -- the payment_transaction insert could fail while
 *    update_balance() still runs. The chain reports nothing back. So the
 *    post-conditions are checked explicitly and the transaction is rolled back
 *    if the world is not what we asked for.
 *
 * 7. The gate insert lives INSIDE the transaction on purpose. Committed
 *    separately, a later failure would leave a ledger row with no credit and
 *    block that payment permanently. Inside, a rollback removes it and the
 *    reconciler can retry.
 *
 * 8. A named lock serialises all crypto credits. ASTPP picks invoice numbers
 *    with an unlocked MAX+1 read-modify-write (libraries/astpp/invoice.php:53-93)
 *    and there is no unique key on invoices.number, so two concurrent credits
 *    to DIFFERENT accounts can collide on the invoice number. The per-account
 *    row lock does not cover that. Top-ups are low frequency, so serialising
 *    them costs nothing. This does not fix the same race against a simultaneous
 *    admin manual recharge, which is pre-existing core behaviour.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Crypto_credit
{
    /** Balance moved. This call is the one that did it. */
    const OUTCOME_CREDITED = 'CREDITED';

    /** Someone already credited this payment. Expected under webhook replay. */
    const OUTCOME_ALREADY_CREDITED = 'ALREADY_CREDITED';

    /** The gate insert affected no rows and no ledger row exists. Do not credit. */
    const OUTCOME_GATE_FAILED = 'GATE_FAILED';

    /** Transient failure. Nothing was committed. Safe to call again. */
    const OUTCOME_RETRYABLE = 'RETRYABLE';

    /** Caller passed something we will not act on. Calling again will not help. */
    const OUTCOME_REJECTED = 'REJECTED';

    /** MySQL named lock serialising all crypto credits. See note 8. */
    const LOCK_NAME = 'astpp_crypto_credit';

    /** Seconds to wait for the named lock before giving up. */
    const LOCK_TIMEOUT = 10;

    /** @var object CodeIgniter super-object. */
    private $CI;

    public function __construct()
    {
        $this->CI =& get_instance();
        $this->CI->load->library('astpp/payment');
    }

    /**
     * Credit an account for a confirmed crypto payment, exactly once.
     *
     * Idempotency key is (processor, processor_ref). processor_ref must be the
     * processor's own stable payment reference -- for Paymento the 32-hex
     * Token, which is stable across callback retries and appears in both the
     * callback and the verify response. It must NOT be a per-delivery id.
     *
     * @param array $args
     *   processor      string  short processor name, <= 32 chars
     *   processor_ref  string  stable payment reference, <= 128 chars
     *   accountid      int     accounts.id
     *   amount         string  decimal string, base currency, positive, <= 5dp
     *   description    string  human-readable, shown on every report and the PDF
     *   payment_by     string  optional, <= 20 chars, defaults to 'Crypto'
     *   extra          array   optional, merged into payment_transaction.transaction_details
     *
     * @return array ['outcome' => self::OUTCOME_*, 'detail' => string,
     *                'payment_transaction_id' => int|null]
     */
    public function credit(array $args)
    {
        $clean = $this->_validate($args);
        if (isset($clean['__reject'])) {
            return $this->_result(self::OUTCOME_REJECTED, $clean['__reject']);
        }

        // Everything that touches the database happens after db_debug has been
        // normalised, so that a failed query returns FALSE for us to handle
        // rather than echoing an error page and calling exit().
        $saved_debug = $this->CI->db->db_debug;
        $this->CI->db->db_debug = false;

        $locked = false;

        try {
            $account = $this->_load_account($clean['accountid']);
            if ($account === null) {
                return $this->_result(self::OUTCOME_REJECTED, 'account_not_found_or_deleted');
            }

            // Confirmed scope decision: prepaid only for v1. For
            // posttoexternal = 1 a credit SUBTRACTS from balance (which there
            // means amount owed) and generate_invoice() is skipped entirely
            // (invoice.php:158-162), so there would be no invoice and no PDF.
            if ((int) $account['posttoexternal'] !== 0) {
                return $this->_result(self::OUTCOME_REJECTED, 'account_is_postpaid');
            }

            if (!$this->_acquire_lock()) {
                return $this->_result(self::OUTCOME_RETRYABLE, 'lock_timeout');
            }
            $locked = true;

            return $this->_credit_locked($clean, $account);

        } catch (Crypto_abort $e) {
            // _credit_locked opens the transaction, so a rollback here is safe
            // even if we never got that far: rolling back outside a
            // transaction is a no-op.
            $this->CI->db->trans_rollback();
            log_message('error', 'crypto_gateway: credit aborted: ' . $e->getMessage());
            return $this->_result(self::OUTCOME_RETRYABLE, $e->getMessage());

        } catch (Exception $e) {
            $this->CI->db->trans_rollback();
            log_message('error', 'crypto_gateway: unexpected: ' . $e->getMessage());
            return $this->_result(self::OUTCOME_RETRYABLE, 'unexpected_exception');

        } finally {
            if ($locked) {
                $this->_release_lock();
            }
            $this->CI->db->db_debug = $saved_debug;
        }
    }

    // ------------------------------------------------------------------
    // The transactional body.
    // ------------------------------------------------------------------

    private function _credit_locked(array $c, array $account)
    {
        $this->CI->db->trans_begin();

        // Row lock, and a clean before-value in one step. Also serialises
        // against any concurrent balance movement on this account.
        $row = $this->_read_row(
            'SELECT balance FROM accounts WHERE id = ? AND deleted = 0 FOR UPDATE',
            array($c['accountid'])
        );
        if ($row === null) {
            throw new Crypto_abort('account_vanished_under_lock');
        }
        $before = $row['balance'];

        // ---------------- THE GATE ----------------
        // Cannot raise a DB error, so db_debug is irrelevant here.
        $this->_exec(
            'INSERT IGNORE INTO crypto_credit_ledger'
            . ' (processor, processor_ref, accountid, credited_amount, created_at)'
            . ' VALUES (?, ?, ?, ?, ?)',
            array($c['processor'], $c['processor_ref'], $c['accountid'], $c['amount'], gmdate('Y-m-d H:i:s'))
        );

        if ((int) $this->CI->db->affected_rows() !== 1) {
            // Either a genuine duplicate, or IGNORE swallowed a different
            // error. These are not the same thing and must not be conflated.
            $existing = $this->_read_row(
                'SELECT id FROM crypto_credit_ledger WHERE processor = ? AND processor_ref = ?',
                array($c['processor'], $c['processor_ref'])
            );
            $this->CI->db->trans_rollback();

            if ($existing !== null) {
                return $this->_result(self::OUTCOME_ALREADY_CREDITED, 'duplicate_delivery');
            }

            log_message('error', 'crypto_gateway: gate insert affected 0 rows and no ledger row exists for '
                . $c['processor'] . '/' . $c['processor_ref']);
            return $this->_result(self::OUTCOME_GATE_FAILED, 'gate_insert_failed');
        }
        // ------------- END OF THE GATE -------------

        $currency = $this->_load_currency($account['currency_id']);

        $payment_arr = array_merge($c['extra'], array(
            'price'             => $c['amount'],
            'payment_by'        => $c['payment_by'],
            'payment_method'    => $c['payment_by'],
            // product_category 3 is what the CUSTOMER-side refill report keys
            // on (user_model.php:148). charge_type REFILL is what the ADMIN
            // refill report keys on (reports_model.php:249). Both are needed;
            // they are different gates on the same row.
            'product_category'  => 3,
            'charge_type'       => 'REFILL',
            'invoice_type'      => 'credit',
            'order_item_id'     => 0,
            'is_apply_tax'      => 'false',
            'is_update_balance' => 'true',
            'transaction_id'    => $c['processor_ref'],
            'description'       => $c['description'],
        ));

        $this->CI->payment->add_payments_transcation($payment_arr, $account, $currency);

        // The chain returns an invoice id (or the string '0'), never the
        // payment_transaction id, and reports no errors. Recover the id and
        // verify the chain actually did what we asked.
        $pt = $this->_read_row(
            'SELECT id FROM payment_transaction WHERE transaction_id = ? ORDER BY id DESC LIMIT 1',
            array($c['processor_ref'])
        );
        if ($pt === null) {
            throw new Crypto_abort('payment_transaction_row_missing');
        }
        $ptid = (int) $pt['id'];

        if ($this->_count('payment_transaction', 'transaction_id = ?', array($c['processor_ref'])) !== 1) {
            throw new Crypto_abort('payment_transaction_row_count_not_one');
        }
        if ($this->_count('invoice_details', 'payment_id = ? AND is_tax = 0', array($ptid)) !== 1) {
            throw new Crypto_abort('invoice_details_row_count_not_one');
        }

        $row = $this->_read_row('SELECT balance FROM accounts WHERE id = ?', array($c['accountid']));
        if ($row === null) {
            throw new Crypto_abort('account_vanished_mid_credit');
        }
        if (!$this->_delta_equals($row['balance'], $before, $c['amount'])) {
            throw new Crypto_abort('balance_delta_mismatch');
        }

        // The one place CodeIgniter does record that a query silently returned
        // FALSE (DB_driver.php:309). Our last line of defence against the
        // chain having failed somewhere we did not think to assert on.
        if ($this->CI->db->trans_status() === false) {
            throw new Crypto_abort('silent_query_failure_in_chain');
        }

        $this->_exec(
            'UPDATE crypto_credit_ledger SET payment_transaction_id = ?'
            . ' WHERE processor = ? AND processor_ref = ?',
            array($ptid, $c['processor'], $c['processor_ref'])
        );

        // No-op when there is no crypto_payment row, which is the case for the
        // slice-1 harness. collision_key is released here so the quoted amount
        // returns to the pool.
        $this->_exec(
            'UPDATE crypto_payment SET status = ?, credited_amount = ?, credited_at = ?,'
            . ' payment_transaction_id = ?, collision_key = NULL, updated_at = ?'
            . ' WHERE processor = ? AND processor_ref = ?',
            array('CREDITED', $c['amount'], gmdate('Y-m-d H:i:s'), $ptid, gmdate('Y-m-d H:i:s'),
                  $c['processor'], $c['processor_ref'])
        );

        if ($this->CI->db->trans_status() === false) {
            throw new Crypto_abort('silent_query_failure_on_bookkeeping');
        }

        $this->CI->db->trans_commit();

        return $this->_result(self::OUTCOME_CREDITED, 'credited', $ptid);
    }

    // ------------------------------------------------------------------
    // Input handling.
    // ------------------------------------------------------------------

    private function _validate(array $a)
    {
        $out = array('extra' => array());

        $processor = isset($a['processor']) ? trim((string) $a['processor']) : '';
        if ($processor === '' || strlen($processor) > 32) {
            return array('__reject' => 'bad_processor');
        }
        $out['processor'] = $processor;

        $ref = isset($a['processor_ref']) ? trim((string) $a['processor_ref']) : '';
        // payment_transaction.transaction_id is varchar(50) and we store the
        // ref there, so anything longer would be silently truncated and stop
        // being a reliable lookup key.
        if ($ref === '' || strlen($ref) > 50) {
            return array('__reject' => 'bad_processor_ref');
        }
        $out['processor_ref'] = $ref;

        $accountid = isset($a['accountid']) ? $a['accountid'] : 0;
        if (!preg_match('/^[0-9]+$/', (string) $accountid) || (int) $accountid < 1) {
            return array('__reject' => 'bad_accountid');
        }
        $out['accountid'] = (int) $accountid;

        // Strict, because invoice.php:240-250 interpolates this straight into
        // raw SQL without escaping. Anything that is not a plain positive
        // decimal is refused here rather than sanitised.
        $amount = isset($a['amount']) ? trim((string) $a['amount']) : '';
        if (!preg_match('/^(0|[1-9][0-9]{0,13})(\.[0-9]{1,5})?$/', $amount)) {
            return array('__reject' => 'bad_amount_format');
        }
        if ((float) $amount <= 0) {
            return array('__reject' => 'amount_not_positive');
        }
        $out['amount'] = $amount;

        $payment_by = isset($a['payment_by']) && $a['payment_by'] !== '' ? (string) $a['payment_by'] : 'Crypto';
        // payment_transaction.payment_method is varchar(20).
        $out['payment_by'] = substr($payment_by, 0, 20);

        $out['description'] = $this->_clean_description(
            isset($a['description']) ? (string) $a['description'] : 'Crypto top-up'
        );

        if (isset($a['extra']) && is_array($a['extra'])) {
            // Never let a caller override the keys that decide direction,
            // amount or reporting placement.
            $reserved = array('price', 'invoice_type', 'is_update_balance', 'charge_type',
                              'product_category', 'transaction_id', 'is_apply_tax',
                              'description', 'payment_by', 'payment_method', 'order_item_id');
            foreach ($a['extra'] as $k => $v) {
                if (!in_array($k, $reserved, true)) {
                    $out['extra'][$k] = $v;
                }
            }
        }

        return $out;
    }

    /**
     * invoice_details.description is varchar(255) and is rendered UNESCAPED
     * into the PDF invoice (views/view_invoice_template.php:242). It is also
     * the only free-text field that appears on every payment surface, so it
     * has to carry everything an operator or customer needs.
     */
    private function _clean_description($s)
    {
        $s = preg_replace('/[\x00-\x1F\x7F]/', ' ', $s);
        $s = htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $s = trim(preg_replace('/\s+/', ' ', $s));
        if ($s === '') {
            $s = 'Crypto top-up';
        }
        return function_exists('mb_substr') ? mb_substr($s, 0, 255, 'UTF-8') : substr($s, 0, 255);
    }

    private function _load_account($accountid)
    {
        return $this->_read_row(
            'SELECT * FROM accounts WHERE id = ? AND deleted = 0',
            array($accountid)
        );
    }

    /**
     * The customer's currency, not the operator's. ASTPP's own admin recharge
     * path gets this wrong -- accounts_model.php:251 looks the currency up by
     * the logged-in admin's currency_id, so an admin in USD refilling a EUR
     * customer records the wrong rate on the payment. We do not copy that.
     */
    private function _load_currency($currency_id)
    {
        $row = $this->_read_row(
            'SELECT currency, currencyrate FROM currency WHERE id = ?',
            array((int) $currency_id)
        );
        if ($row !== null) {
            return $row;
        }

        $base = isset(Common_model::$global_config['system_config']['base_currency'])
            ? Common_model::$global_config['system_config']['base_currency']
            : '';
        $row = $this->_read_row(
            'SELECT currency, currencyrate FROM currency WHERE currency = ?',
            array($base)
        );

        return $row !== null ? $row : array('currency' => $base, 'currencyrate' => '1.000');
    }

    // ------------------------------------------------------------------
    // Query helpers. Every one of these assumes db_debug is FALSE, which
    // means a failed query returns FALSE instead of halting -- so the return
    // value has to be checked every single time.
    // ------------------------------------------------------------------

    private function _exec($sql, $binds = array())
    {
        $ok = $this->CI->db->query($sql, $binds);
        if ($ok !== true) {
            throw new Crypto_abort('write_query_failed: ' . substr($sql, 0, 60));
        }
        return true;
    }

    private function _read_row($sql, $binds = array())
    {
        $q = $this->CI->db->query($sql, $binds);
        if (!is_object($q)) {
            throw new Crypto_abort('read_query_failed: ' . substr($sql, 0, 60));
        }
        if ($q->num_rows() < 1) {
            return null;
        }
        return (array) $q->row_array();
    }

    private function _count($table, $where, $binds)
    {
        $row = $this->_read_row('SELECT COUNT(*) AS c FROM ' . $table . ' WHERE ' . $where, $binds);
        return $row === null ? 0 : (int) $row['c'];
    }

    /**
     * Exact decimal comparison, done by MySQL rather than PHP.
     *
     * accounts.balance is decimal(20,5). Comparing it in PHP means going
     * through a float, and 20-digit decimals do not survive that. Letting the
     * database do the arithmetic in DECIMAL is exact and costs one round trip
     * inside a transaction we are already holding.
     */
    private function _delta_equals($after, $before, $expected)
    {
        $row = $this->_read_row(
            'SELECT CAST(? AS DECIMAL(20,5)) - CAST(? AS DECIMAL(20,5))'
            . ' = CAST(? AS DECIMAL(20,5)) AS ok',
            array($after, $before, $expected)
        );

        return $row !== null && (int) $row['ok'] === 1;
    }

    // ------------------------------------------------------------------
    // Named lock. See note 8 at the top of this file.
    // ------------------------------------------------------------------

    private function _acquire_lock()
    {
        $q = $this->CI->db->query('SELECT GET_LOCK(?, ?) AS got',
            array(self::LOCK_NAME, self::LOCK_TIMEOUT));
        if (!is_object($q) || $q->num_rows() < 1) {
            return false;
        }
        $row = $q->row_array();
        // 1 acquired, 0 timed out, NULL error.
        return isset($row['got']) && (int) $row['got'] === 1;
    }

    private function _release_lock()
    {
        // Deliberately unchecked: a failure here cannot affect correctness,
        // and the lock is released when the connection closes regardless.
        $this->CI->db->query('SELECT RELEASE_LOCK(?)', array(self::LOCK_NAME));
    }

    private function _result($outcome, $detail, $ptid = null)
    {
        return array(
            'outcome'                => $outcome,
            'detail'                 => $detail,
            'payment_transaction_id' => $ptid,
        );
    }
}

/**
 * Internal control flow only. Signals "roll back and let the caller retry".
 * Never surfaced to a processor or a customer.
 */
class Crypto_abort extends Exception
{
}
