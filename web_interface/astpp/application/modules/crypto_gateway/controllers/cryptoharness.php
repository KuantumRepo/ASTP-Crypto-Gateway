<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- slice 1 test worker.
 *
 * One process, one credit attempt. The concurrency in the idempotency test
 * comes from running many of these at once, which is the only way to actually
 * exercise the UNIQUE constraint: a sequential replay only proves that code
 * read a row and made a decision, whereas concurrent replays prove that InnoDB
 * refuses the second insert.
 *
 * TWO INDEPENDENT GUARDS, because this endpoint moves money:
 *
 *   1. CLI only. Over HTTP the SAPI is apache2handler / fpm / cgi and never
 *      'cli', so a web request can never reach the body of any method here.
 *      That alone makes it unreachable in production.
 *   2. CRYPTO_GATEWAY_HARNESS=1 must be in the environment. A shell on the box
 *      is not enough on its own.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Cryptoharness extends MX_Controller
{
    public function __construct()
    {
        parent::__construct();

        if (php_sapi_name() !== 'cli') {
            // No output, no hint that this exists.
            exit(0);
        }
        if (getenv('CRYPTO_GATEWAY_HARNESS') !== '1') {
            fwrite(STDERR, "refused: CRYPTO_GATEWAY_HARNESS is not set to 1\n");
            exit(2);
        }

        // Drive the credit path under a real locale, so "the money is the same
        // in German" is measured rather than assumed.
        //
        // ASTPP does this to itself for real: application/libraries/locale.php:46
        // calls setlocale(LC_ALL, ...), and LC_ALL includes LC_NUMERIC, which
        // under PHP 7.x makes casting a float to string emit a decimal comma.
        // Reproducing it here means the end-to-end assertion exercises the
        // hazard rather than a description of it.
        $locale = getenv('CRYPTO_GATEWAY_LOCALE');
        if ($locale !== false && $locale !== '') {
            if (setlocale(LC_ALL, $locale) === false) {
                // Never continue quietly: a locale that failed to apply would
                // make every locale assertion pass without testing anything.
                fwrite(STDERR, "refused: locale $locale is not available in this image\n");
                exit(3);
            }
        }

        $this->load->library('crypto_credit');
    }

    /**
     * Attempt exactly one credit.
     *
     * Usage: crypto_gateway/cryptoharness/credit/<accountid>/<amount>/<ref>
     *
     * Arguments must be lowercase and limited to digits, dots and hyphens --
     * config.php:134 sets permitted_uri_chars to 'a-z 0-9~%.:_\-', and CI
     * applies that filter to CLI arguments too.
     */
    public function credit($accountid = '', $amount = '', $ref = '', $mode = 'debugoff')
    {
        // The matrix has to cover both of CodeIgniter's failure modes, which
        // are configured by $db['default']['db_debug'] in
        // application/config/database.php. That file is core and is not edited
        // here; the flag is set on the live connection instead.
        //
        // This is a faithful substitution. Crypto_credit reads
        // $this->CI->db->db_debug, forces it to FALSE, and restores it
        // afterwards -- it cannot tell whether the value it found came from
        // the config file or from this line, so both paths exercise exactly
        // the same code.
        $this->db->db_debug = ($mode === 'debugon');

        $started = microtime(true);

        $res = $this->crypto_credit->credit(array(
            'processor'     => 'stub',
            'processor_ref' => $ref,
            'accountid'     => $accountid,
            'amount'        => $amount,
            'payment_by'    => 'Crypto',
            'description'   => 'Slice 1 harness credit ref ' . $ref,
            'extra'         => array(
                'crypto_asset'   => 'BTC',
                'crypto_network' => 'Bitcoin',
                'harness'        => true,
            ),
        ));

        $this->_emit(array(
            'pid'      => getmypid(),
            'outcome'  => $res['outcome'],
            'detail'   => $res['detail'],
            'ptid'     => $res['payment_transaction_id'],
            'ms'       => round((microtime(true) - $started) * 1000),
            'db_debug' => $this->db->db_debug ? 1 : 0,
        ));
    }

    /**
     * Everything the assertions need, in one read.
     *
     * Usage: crypto_gateway/cryptoharness/snapshot/<accountid>/<ref>
     */
    public function snapshot($accountid = '', $ref = '')
    {
        $bal = $this->db->query(
            'SELECT balance FROM accounts WHERE id = ?', array((int) $accountid));

        $this->_emit(array(
            'balance'          => is_object($bal) && $bal->num_rows() ? $bal->row()->balance : null,
            'ledger_rows'      => $this->_count('crypto_credit_ledger', 'processor_ref = ?', $ref),
            'payment_rows'     => $this->_count('payment_transaction', 'transaction_id = ?', $ref),
            'invoice_detail_rows' => $this->_count(
                'invoice_details',
                'payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id = ?)', $ref),
            'invoice_rows'     => $this->_count(
                'invoices',
                'payment_id IN (SELECT id FROM payment_transaction WHERE transaction_id = ?)', $ref),
        ));
    }

    /**
     * Remove every trace of one harness reference so a run can be repeated.
     *
     * Refuses any reference not beginning with 'test', so it cannot be pointed
     * at a real payment even by accident.
     *
     * Usage: crypto_gateway/cryptoharness/purge/<ref>
     */
    public function purge($ref = '')
    {
        if (strpos($ref, 'test') !== 0) {
            fwrite(STDERR, "refused: purge only accepts references beginning with 'test'\n");
            exit(2);
        }

        $ids = array();
        $q = $this->db->query(
            'SELECT id FROM payment_transaction WHERE transaction_id = ?', array($ref));
        if (is_object($q)) {
            foreach ($q->result_array() as $r) {
                $ids[] = (int) $r['id'];
            }
        }

        if (!empty($ids)) {
            $in = implode(',', $ids);
            // Guarded for the same reason as _count(): a purge that runs while
            // the fault injection has invoice_details hidden must not die.
            if ($this->_table_exists('invoice_details')) {
                $this->db->query('DELETE FROM invoice_details WHERE payment_id IN (' . $in . ')');
            }
            $this->db->query('DELETE FROM invoices WHERE payment_id IN (' . $in . ')');
            $this->db->query('DELETE FROM payment_transaction WHERE id IN (' . $in . ')');
        }
        $this->db->query('DELETE FROM crypto_credit_ledger WHERE processor_ref = ?', array($ref));
        $this->db->query('DELETE FROM crypto_payment WHERE processor_ref = ?', array($ref));

        $this->_emit(array('purged' => $ref, 'payment_transaction_ids' => implode('|', $ids)));
    }

    /**
     * Set an account's login password through the app's own encoder, so the
     * journey test can log in over HTTP exactly as a customer would.
     *
     * Usage: crypto_gateway/cryptoharness/setpassword/<accountid>/<password>
     */
    public function setpassword($accountid = '', $password = '')
    {
        $this->load->library('astpp/common');
        $enc = $this->common->encode((string) $password);
        $this->db->query('UPDATE accounts SET password = ? WHERE id = ?',
            array($enc, (int) $accountid));
        $this->_emit(array('accountid' => (int) $accountid, 'password_set' => 1));
    }

    /**
     * Set accounts.balance to a known value so a run starts from a clean base.
     *
     * Usage: crypto_gateway/cryptoharness/setbalance/<accountid>/<amount>
     */
    public function setbalance($accountid = '', $amount = '0')
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,13})(\.[0-9]{1,5})?$/', $amount)) {
            fwrite(STDERR, "refused: bad amount\n");
            exit(2);
        }
        $this->db->query('UPDATE accounts SET balance = ? WHERE id = ?',
            array($amount, (int) $accountid));

        $this->_emit(array('accountid' => (int) $accountid, 'balance' => $amount));
    }

    // ------------------------------------------------------------------

    /**
     * True when $table is present in the current schema.
     *
     * run_docker.sh's third configuration renames invoice_details away to
     * force a failure part-way through the credit chain. Under db_debug=TRUE
     * CodeIgniter answers a query against a missing table by echoing an HTML
     * error page and calling exit() (system/database/DB_driver.php:301-336),
     * which would kill the harness's own bookkeeping before a single assertion
     * ran. The harness therefore looks before it queries.
     */
    private function _table_exists($table)
    {
        $q = $this->db->query(
            'SELECT COUNT(*) AS c FROM information_schema.tables'
            . ' WHERE table_schema = DATABASE() AND table_name = ?', array($table));
        return is_object($q) && $q->num_rows() ? ((int) $q->row()->c) > 0 : FALSE;
    }

    private function _count($table, $where, $bind)
    {
        // A table the fault injection has hidden holds no rows by definition,
        // so 0 is the honest answer and the rollback assertions read naturally.
        // This masks nothing: the credit runs expect 1, so a table that has
        // gone missing when it should not have still fails them loudly.
        if (!$this->_table_exists($table)) {
            return 0;
        }

        $q = $this->db->query(
            'SELECT COUNT(*) AS c FROM ' . $table . ' WHERE ' . $where, array($bind));
        return is_object($q) && $q->num_rows() ? (int) $q->row()->c : -1;
    }

    /** One line of key=value pairs, easy for the runner to parse. */
    private function _emit(array $kv)
    {
        $parts = array();
        foreach ($kv as $k => $v) {
            $parts[] = $k . '=' . ($v === null ? '' : $v);
        }
        echo implode(' ', $parts) . "\n";
    }
}
