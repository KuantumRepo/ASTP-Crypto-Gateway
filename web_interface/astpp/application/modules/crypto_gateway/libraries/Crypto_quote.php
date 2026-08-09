<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- what we ask the customer to pay.
 *
 * ---------------------------------------------------------------------------
 * Not one float, anywhere
 * ---------------------------------------------------------------------------
 *
 * Every amount here is a decimal STRING and every operation is bcmath. No
 * value in this class is ever cast to float, and that is a correctness
 * requirement rather than a preference:
 *
 *   - accounts.balance is decimal(20,5) and on-chain amounts run to 18 decimal
 *     places. Neither survives a round trip through a double.
 *   - Under PHP 7.x, casting a float to string is LOCALE-DEPENDENT. ASTPP calls
 *     setlocale(LC_ALL, ...) in application/libraries/locale.php:46, and LC_ALL
 *     includes LC_NUMERIC, so a German customer's session turns 12.5 into the
 *     string "12,5" -- which MySQL then reads as 12. The bundled TCPDF defends
 *     itself with setlocale(LC_NUMERIC, 'C') at tcpdf.php:6266, which is how we
 *     know this is a live hazard in this codebase and not a hypothetical.
 *
 * bcmath is immune because it never involves a float in the first place. The
 * test suite runs the whole flow under de_DE.UTF-8 and requires byte-identical
 * results.
 *
 * ---------------------------------------------------------------------------
 * The random offset is not optional
 * ---------------------------------------------------------------------------
 *
 * On account-based chains -- Ethereum, Tron, Solana -- Paymento uses ONE static
 * merchant address and matches incoming payments to open invoices BY AMOUNT.
 * Only UTXO chains get a derived address per invoice. So two customers topping
 * up EUR 500 in USDT produce identical expected amounts, and the processor
 * cannot tell whose money arrived.
 *
 * A percentage markup does not fix this, because it is deterministic: two
 * identical requests still produce two identical totals. A random per-invoice
 * offset does, and it has to be random for exactly that reason.
 *
 * The offset alone still collides by chance -- with 99 possible values, two
 * open invoices for the same base amount collide about 1% of the time. That is
 * what collision_key and its UNIQUE constraint are for: the caller re-rolls
 * until the database accepts one. Uniqueness is enforced by InnoDB, not by
 * checking first, for the same reason the credit gate is.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Crypto_quote
{
    /** Matches accounts.balance and crypto_payment's decimal(20,5) columns. */
    const SCALE = 5;

    /**
     * A customer-supplied amount, in the only form we accept.
     *
     * Deliberately narrow: no leading +, no minus, no exponent, no thousands
     * separator, no comma, at most 5 decimal places.
     *
     * The rule is about VALUE, not tidiness. Anything that could change what the
     * number means is rejected rather than coerced -- "12,50" is 12.50 to a
     * German and 1250 to bcmath, and guessing which is how you charge somebody
     * the wrong amount. Surrounding whitespace changes nothing about the value,
     * so it is trimmed: " 25.00" can only mean 25.00, and browsers and
     * autofill produce it constantly. Refusing it would be strictness with
     * nothing behind it.
     */
    const AMOUNT_RE = '/^(0|[1-9][0-9]{0,9})(\.[0-9]{1,5})?$/';

    /** @var string Decimal string percentage, e.g. "2.5" for 2.5%. */
    private $markup_percent;

    /** @var string Decimal string. */
    private $min_topup;

    /** @var string Decimal string. Empty means no ceiling. */
    private $max_topup;

    /** @var int */
    private $offset_min_cents;

    /** @var int */
    private $offset_max_cents;

    /** @var callable|null Test seam. NULL means real randomness. */
    private $offset_source;

    public function __construct($params = array())
    {
        $params = is_array($params) ? $params : array();

        $this->markup_percent = $this->_clean_decimal(
            isset($params['markup_percent']) ? $params['markup_percent'] : '0', '0');

        // ASTPP ships no recharge minimum or maximum of its own -- the only
        // related setting in the schema is products_topuplist, which is a
        // product list rather than a limit -- so there is nothing to inherit and
        // these are ours. A floor is required regardless of ASTPP: a top-up
        // smaller than network fees plus the processor's per-coin minimum is
        // nonsense, and would be charged to us.
        $this->min_topup = $this->_clean_decimal(
            isset($params['min_topup']) ? $params['min_topup'] : '5', '5');

        $this->max_topup = isset($params['max_topup']) && $params['max_topup'] !== ''
            ? $this->_clean_decimal($params['max_topup'], '') : '';

        $this->offset_min_cents = isset($params['offset_min_cents']) ? (int) $params['offset_min_cents'] : 1;
        $this->offset_max_cents = isset($params['offset_max_cents']) ? (int) $params['offset_max_cents'] : 99;

        if ($this->offset_min_cents < 1) {
            $this->offset_min_cents = 1;
        }
        if ($this->offset_max_cents < $this->offset_min_cents) {
            $this->offset_max_cents = $this->offset_min_cents;
        }

        $this->offset_source = isset($params['offset_source']) && is_callable($params['offset_source'])
            ? $params['offset_source'] : null;
    }

    /**
     * Turn a requested amount into what the processor will be asked to collect.
     *
     * @param  string $requested Decimal string, as typed by the customer.
     * @param  string $processor Machine name, for the collision key.
     * @param  string $currency  Quote currency code.
     * @return array
     * @throws Crypto_quote_error
     */
    public function quote($requested, $processor, $currency)
    {
        $requested = is_string($requested) ? trim($requested) : '';

        if (!preg_match(self::AMOUNT_RE, $requested)) {
            throw new Crypto_quote_error('amount_malformed');
        }

        // bccomp rather than < : comparing decimal strings numerically in PHP
        // would cast them to float, which is the thing this class exists to
        // avoid.
        if (bccomp($requested, $this->min_topup, self::SCALE) < 0) {
            throw new Crypto_quote_error('amount_below_minimum');
        }
        if ($this->max_topup !== '' && bccomp($requested, $this->max_topup, self::SCALE) > 0) {
            throw new Crypto_quote_error('amount_above_maximum');
        }

        $requested = $this->_scale($requested);

        // Markup folded into the total rather than shown as a line item, but
        // recorded separately so reporting can still see it.
        $markup = $this->_scale(
            bcdiv(bcmul($requested, $this->markup_percent, self::SCALE + 3), '100', self::SCALE + 3));

        $offset = $this->_scale(bcdiv((string) $this->_offset_cents(), '100', self::SCALE + 3));

        $quoted = $this->_scale(bcadd(bcadd($requested, $markup, self::SCALE), $offset, self::SCALE));

        return array(
            'requested_amount' => $requested,
            'markup_amount'    => $markup,
            'offset_amount'    => $offset,
            'quoted_amount'    => $quoted,
            'quote_currency'   => $currency,
            'collision_key'    => $this->collision_key($processor, $currency, $quoted),
        );
    }

    /**
     * The value whose UNIQUE constraint stops two open invoices sharing an
     * expected amount on a chain that matches by amount.
     *
     * Scoped by processor and currency because the ambiguity is: could the
     * processor confuse these two payments? Two different processors never can.
     *
     * Fits crypto_payment.collision_key, varchar(32).
     */
    public function collision_key($processor, $currency, $quoted_amount)
    {
        return substr(sha1($processor . '|' . strtoupper($currency) . '|' . $quoted_amount), 0, 32);
    }

    public function minimum()
    {
        return $this->min_topup;
    }

    public function maximum()
    {
        return $this->max_topup;
    }

    // ------------------------------------------------------------------

    /**
     * A whole number of cents in [offset_min_cents, offset_max_cents].
     *
     * random_int, not rand or mt_rand: this value is what stops one customer's
     * payment being matched to another customer's invoice, so a predictable
     * sequence would let someone deliberately collide with a pending top-up.
     * That makes it a security value, and security values come from the CSPRNG.
     */
    private function _offset_cents()
    {
        if ($this->offset_source !== null) {
            $c = (int) call_user_func($this->offset_source, $this->offset_min_cents, $this->offset_max_cents);
            if ($c < $this->offset_min_cents) {
                $c = $this->offset_min_cents;
            }
            if ($c > $this->offset_max_cents) {
                $c = $this->offset_max_cents;
            }
            return $c;
        }

        return random_int($this->offset_min_cents, $this->offset_max_cents);
    }

    /** Normalise to SCALE decimal places without ever touching a float. */
    private function _scale($v)
    {
        return bcadd((string) $v, '0', self::SCALE);
    }

    /**
     * Accept a stored setting only if it is a plain decimal.
     *
     * Settings come from an admin-editable table, so a value that has picked up
     * a comma -- from a German admin's browser, or a spreadsheet paste -- must
     * not silently become something else. bcmath parses "2,5" as 2, which would
     * quietly change the markup rather than fail.
     */
    private function _clean_decimal($v, $fallback)
    {
        $v = is_string($v) ? trim($v) : (is_numeric($v) ? (string) $v : '');
        return preg_match('/^(0|[1-9][0-9]{0,9})(\.[0-9]{1,5})?$/', $v) ? $v : $fallback;
    }
}

/**
 * The customer asked for something we will not quote. Distinct from a
 * processor failure: retrying will not help, the input has to change.
 */
class Crypto_quote_error extends Exception
{
}
