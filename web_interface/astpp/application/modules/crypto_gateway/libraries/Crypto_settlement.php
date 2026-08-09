<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

require_once dirname(__FILE__) . '/Crypto_processor_factory.php';

/**
 * Crypto Gateway -- the settlement step, shared by everything that settles.
 *
 * Extracted from the webhook controller the moment a second caller (the
 * reconciler) existed, because the reconciler is the only component that can
 * credit WITHOUT an inbound delivery -- and if it had its own crediting code,
 * that would be two places to get idempotency wrong. There is exactly one
 * implementation of "credit what settled, once, when terminal", and this is
 * it. The webhook and the reconciler differ only in how they came to hold a
 * payment row and a state; from that point on they are the same code.
 *
 * Concurrency needs no cooperation from callers: the exactly-once guarantee
 * is crypto_credit_ledger's UNIQUE constraint inside Crypto_credit, so a
 * webhook landing mid-reconcile, or two of anything overlapping, resolves to
 * one CREDITED and the rest ALREADY_CREDITED.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Crypto_settlement
{
    /** @var object CodeIgniter super-object. */
    private $CI;

    public function __construct()
    {
        $this->CI =& get_instance();
        $this->CI->load->library('crypto_credit');
    }

    /**
     * Apply one authoritative state report to one payment row.
     *
     * @param array                $payment   crypto_payment row: id, accountid,
     *                                        requested_amount, status, settled_ref.
     * @param Crypto_payment_state $state     From the authenticated fetch.
     * @param string               $name      Processor name (registry key).
     * @param string               $fetch_ref Payment-level handle this report
     *                                        came under; the creation-time ref
     *                                        when there is no narrower one.
     * @param array                $settings  All add-on settings.
     *
     * @return array outcome  not_creditable | credited | already_credited |
     *                        second_settlement | rejected | retryable
     *               closed   bool -- row closed as terminal-unpaid
     *               basis, credited_amount, overpaid_amount, shortfall_amount,
     *               payment_transaction_id, detail
     */
    public function settle($payment, $state, $name, $fetch_ref, array $settings)
    {
        $accepted = Crypto_processor_factory::accepted_bases($settings);

        $out = array(
            'outcome' => 'not_creditable',
            'closed'  => false,
            'basis'   => is_object($state) ? $state->proven_basis() : 'NONE',
            'credited_amount'        => null,
            'overpaid_amount'        => null,
            'shortfall_amount'       => null,
            'payment_transaction_id' => null,
            'detail'  => '',
        );

        if (!is_object($state) || !$state->is_creditable($accepted)) {

            // A terminal payment that credits nothing is still OVER. Closing
            // releases its collision key -- NULL does not collide in MySQL, so
            // the quoted amount becomes usable again -- and leaves a status an
            // operator can query, instead of an OPEN row that looks like it is
            // still waiting for money. EXPIRED rows close the same way: local
            // expiry is bookkeeping, not knowledge, and the processor's
            // terminal verdict supersedes it.
            if (is_object($state) && $state->terminal) {
                $this->CI->db->query(
                    'UPDATE crypto_payment SET status = ?, review_reason = ?, needs_review = 1,'
                    . ' collision_key = NULL, updated_at = NOW()'
                    . " WHERE id = ? AND status IN ('OPEN', 'EXPIRED')",
                    array('CLOSED_UNPAID',
                        'terminal_without_creditable_settlement: ' . $state->status,
                        (int) $payment['id']));
                $out['closed'] = true;
            }
            return $out;
        }

        // The settlement rule: credit what settled, once, when terminal.
        // No tolerance band, no pro-rata -- underpayment tolerance is a
        // dashboard setting at the processor, applied by them before they
        // report. Less settled, less credited. Overpayment credits the
        // requested amount and records the excess; never auto-refunded.
        $requested = (string) $payment['requested_amount'];
        $credit    = $state->creditable_amount($requested);
        $overpaid  = bccomp((string) $state->settled_fiat, $requested, 5) > 0
            ? bcsub((string) $state->settled_fiat, $requested, 5) : '0.00000';
        $shortfall = bccomp($credit, $requested, 5) < 0
            ? bcsub($requested, $credit, 5) : '0.00000';

        $basis = $state->proven_basis();
        $ref   = (string) $payment['processor_ref'];

        $res = $this->CI->crypto_credit->credit(array(
            'processor'     => $name,
            'processor_ref' => $ref,
            'accountid'     => (int) $payment['accountid'],
            'amount'        => $credit,
            'payment_by'    => 'Crypto',
            'description'   => 'Crypto top-up ' . $name . ' ref ' . $ref,
            'extra'         => array(
                'crypto_asset'           => $state->asset,
                'crypto_network'         => $state->network,
                'confirmation_basis'     => $basis,
                'confirmation_processor' => $name,
                'settled_fiat'           => (string) $state->settled_fiat,
            ),
        ));

        $out['basis']                  = $basis;
        $out['credited_amount']        = $credit;
        $out['overpaid_amount']        = $overpaid;
        $out['shortfall_amount']       = $shortfall;
        $out['payment_transaction_id'] = $res['payment_transaction_id'];
        $out['detail']                 = $res['detail'];

        if ($res['outcome'] === Crypto_credit::OUTCOME_CREDITED) {
            $this->CI->db->query(
                'UPDATE crypto_payment SET status = ?, credited_amount = ?,'
                . ' overpaid_amount = ?, shortfall_amount = ?,'
                . ' payment_transaction_id = ?, settled_ref = ?, credited_at = NOW(),'
                . ' collision_key = NULL, updated_at = NOW() WHERE id = ?',
                array('CREDITED', $credit, $overpaid, $shortfall,
                    $res['payment_transaction_id'], $fetch_ref, (int) $payment['id']));
            $out['outcome'] = 'credited';
            return $out;
        }

        if ($res['outcome'] === Crypto_credit::OUTCOME_ALREADY_CREDITED) {

            // Two situations that must not be conflated. The SAME settlement
            // redelivered -- fetch_ref matches the settled_ref pinned at
            // credit time -- is a retry: expected, absorbed silently. A
            // DIFFERENT creditable settlement under a credited reference is
            // real money received that nothing credited (an abandoned first
            // attempt landing late, or a double payment): flagged for review
            // and shouted into the log.
            if ((string) $payment['settled_ref'] !== ''
                && $fetch_ref !== (string) $payment['settled_ref']) {

                log_message('error', 'crypto_gateway: SECOND SETTLEMENT against credited '
                    . $name . ' ref ' . $ref . ': payment-level ' . $fetch_ref
                    . ' settled after ' . $payment['settled_ref'] . ' was credited.'
                    . ' Funds received, nothing credited. Needs manual review.');

                $this->CI->db->query(
                    'UPDATE crypto_payment SET review_reason = ?, needs_review = 1, updated_at = NOW()'
                    . ' WHERE id = ?',
                    array('second_settlement:' . substr($fetch_ref, 0, 100),
                        (int) $payment['id']));

                $out['outcome'] = 'second_settlement';
                return $out;
            }

            $out['outcome'] = 'already_credited';
            return $out;
        }

        // REJECTED / RETRYABLE / GATE_FAILED from the credit gate.
        $out['outcome'] = strtolower($res['outcome']);
        return $out;
    }
}
