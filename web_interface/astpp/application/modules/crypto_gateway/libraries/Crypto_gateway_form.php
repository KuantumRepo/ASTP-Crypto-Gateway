<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- grid and search definitions.
 *
 * Column-array shape copied from user_form.php:2952 (build_user_refill_report):
 * [header, width, row key, arg1, arg2, formatter-on-astpp/common, editable/
 * hide, sortable, align]. Action cells are HTML computed in the model query,
 * passed through with an empty formatter -- the same way stock grids render
 * status badges.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Crypto_gateway_form
{
    private $CI;

    public function __construct()
    {
        $this->CI =& get_instance();
    }

    // ------------------------------------------------------------------
    // Customer pending grid.
    // ------------------------------------------------------------------

    public function build_pending_grid()
    {
        return json_encode(array(
            array(gettext('Date'), '120', 'created_at', 'created_at', 'created_at', 'convert_GMT_to', '', 'true', 'center'),
            array(gettext('Amount') . ' (EUR)', '100', 'requested_amount', '', '', '', '', 'true', 'right'),
            array(gettext('Total To Pay') . ' (EUR)', '110', 'quoted_amount', '', '', '', '', 'true', 'right'),
            array(gettext('Status'), '110', 'display_status', '', '', '', '', 'true', 'center'),
            array(gettext('Expires'), '130', 'expires_at', 'expires_at', 'expires_at', 'convert_GMT_to', '', 'true', 'center'),
            array(gettext('Manage'), '160', 'manage', '', '', '', '', 'false', 'center'),
        ));
    }

    public function build_pending_search()
    {
        $form['forms'] = array(
            base_url() . 'crypto_gateway/pending_search/',
            array('id' => 'pending_search', 'name' => 'pending_search'),
        );
        $form[gettext('Search')] = array(
            array(gettext('From Date'), 'INPUT', array('name' => 'created_at[]', 'id' => 'from_date', 'size' => '20', 'class' => 'text field medium'), '', 'tOOL TIP', ''),
            array(gettext('To Date'), 'INPUT', array('name' => 'created_at[]', 'id' => 'to_date', 'size' => '20', 'class' => 'text field medium'), '', 'tOOL TIP', ''),
            array('', 'HIDDEN', array('name' => 'ajax_search', 'value' => '1'), '', '', ''),
            array('', 'HIDDEN', array('name' => 'advance_search', 'value' => '1'), '', '', ''),
        );
        $form['button_search'] = array('name' => 'action', 'id' => 'pending_search_btn', 'content' => gettext('Search'), 'value' => 'save', 'type' => 'button', 'class' => 'btn btn-success');
        $form['button_reset']  = array('name' => 'action', 'id' => 'id_reset', 'content' => gettext('Clear'), 'value' => 'cancel', 'type' => 'button', 'class' => 'btn btn-line-sky margin-x-10');
        return $form;
    }

    // ------------------------------------------------------------------
    // Admin payments grid / review queue.
    // ------------------------------------------------------------------

    public function build_payments_grid()
    {
        return json_encode(array(
            array(gettext('Date'), '110', 'created_at', 'created_at', 'created_at', 'convert_GMT_to', '', 'true', 'center'),
            array(gettext('Account'), '90', 'account_number', '', '', '', '', 'true', 'center'),
            array(gettext('Processor'), '90', 'processor', '', '', '', '', 'true', 'center'),
            array(gettext('Reference'), '170', 'processor_ref', '', '', '', '', 'true', 'left'),
            array(gettext('Requested'), '90', 'requested_amount', '', '', '', '', 'true', 'right'),
            array(gettext('Credited'), '90', 'credited_amount', '', '', '', '', 'true', 'right'),
            array(gettext('Status'), '100', 'display_status', '', '', '', '', 'true', 'center'),
            array(gettext('Review'), '190', 'review_display', '', '', '', '', 'true', 'left'),
            array(gettext('Manage'), '110', 'manage', '', '', '', '', 'false', 'center'),
        ));
    }

    public function build_payments_search()
    {
        $form['forms'] = array(
            base_url() . 'crypto_gateway/payments_search/',
            array('id' => 'payments_search', 'name' => 'payments_search'),
        );
        $form[gettext('Search')] = array(
            array(gettext('Status'), array('name' => 'status', 'style' => 'width:150px;'), 'SELECT', '', '', 'tOOL TIP', '', '', '', '',
                '', 'status', array(
                    '' => gettext('All'), 'OPEN' => 'OPEN', 'CREDITED' => 'CREDITED',
                    'EXPIRED' => 'EXPIRED', 'CLOSED_UNPAID' => 'CLOSED_UNPAID',
                    'CANCELLED' => 'CANCELLED',
                )),
            array(gettext('Needs Review'), array('name' => 'needs_review', 'style' => 'width:150px;'), 'SELECT', '', '', 'tOOL TIP', '', '', '', '',
                '', 'needs_review', array('' => gettext('All'), '1' => gettext('Yes'))),
            array('', 'HIDDEN', array('name' => 'ajax_search', 'value' => '1'), '', '', ''),
            array('', 'HIDDEN', array('name' => 'advance_search', 'value' => '1'), '', '', ''),
        );
        $form['button_search'] = array('name' => 'action', 'id' => 'payments_search_btn', 'content' => gettext('Search'), 'value' => 'save', 'type' => 'button', 'class' => 'btn btn-success');
        $form['button_reset']  = array('name' => 'action', 'id' => 'id_reset', 'content' => gettext('Clear'), 'value' => 'cancel', 'type' => 'button', 'class' => 'btn btn-line-sky margin-x-10');
        return $form;
    }
}
