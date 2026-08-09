<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- list screens: customer pending top-ups, admin payments.
 *
 * This is the module-default controller ON PURPOSE. The flexigrid JSON feed
 * URL is derived client-side from the first two path segments plus "_json"
 * (assets/js/module_js/generate_grid.js:137-149), so a grid page must live at
 * <module>/<method> -- crypto_gateway/pending -> crypto_gateway/pending_json.
 * A named controller would put its name in segment two and break the feed.
 *
 * Screens are modelled 1:1 on existing ones so they read as part of the panel:
 *   pending*   -> user/user_refill_report quartet (list/json/search/clear)
 *   payments*  -> refill_coupon/refill_coupon_list quartet
 * Row actions are HTML built in the model query -- the same mechanism that
 * renders status badges in stock grids (build_grid does not escape cells);
 * the core action-button builder only knows EDIT/DELETE and cannot say
 * "Resume".
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Crypto_gateway extends MX_Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->load->helper('template_inheritance');
        $this->load->library('session');
        $this->load->library('astpp/form');
        $this->load->library('crypto_gateway_form');
        $this->load->model('crypto_gateway_model');
        $this->load->database();

        if ($this->session->userdata('user_login') == FALSE) {
            redirect(base_url() . 'login/login');
        }
    }

    // ------------------------------------------------------------------
    // Guards. ASTPP has no global auth hook; every controller guards inline.
    // ------------------------------------------------------------------

    /**
     * Customer (0) or provider (3); everyone else to the dashboard.
     *
     * Crypto Top-Ups and Resume/Cancel are customer-facing by design: the
     * flow tops up the session account's own balance, and an admin has no
     * account balance to top up. An admin who follows the URL is bounced
     * rather than shown a broken page -- and told why, so the redirect does
     * not read as the page silently failing to load. The admin's view of
     * these payments is the separate Crypto Payments screen (_admin_only).
     */
    private function _customer_only()
    {
        $type = (int) $this->session->userdata('logintype');
        if ($type !== 0 && $type !== 3) {
            $this->session->set_flashdata('astpp_notification', gettext(
                'Crypto Top-Ups is a customer-facing page for topping up an'
                . ' account balance. To review crypto payments as an admin,'
                . ' open Billing > Crypto Payments.'));
            redirect(base_url() . 'dashboard/');
        }
        $acc = $this->session->userdata('accountinfo');
        if (!is_array($acc) || !isset($acc['id'])) {
            redirect(base_url() . 'login/login');
        }
        return (int) $acc['id'];
    }

    /**
     * Admin side -- SUPER-ADMIN ONLY, checked positively.
     *
     * userlevel_logintype is the raw account type (-1 for super-admin). We do
     * NOT trust ASTPP's module ACL for this: permission.php:75 uses assignment
     * instead of comparison, so it fails open for resellers (logintype 1) on
     * every install -- a reseller would otherwise reach the payments grid and
     * the review action. Everything that is not super-admin is bounced here;
     * customers/providers go to their own portal, everyone else to the
     * dashboard.
     */
    private function _admin_only()
    {
        if ((string) $this->session->userdata('userlevel_logintype') === '-1') {
            return;
        }
        $type = (int) $this->session->userdata('logintype');
        redirect(base_url() . (($type === 0 || $type === 3) ? 'user/user/' : 'dashboard/'));
    }

    // ------------------------------------------------------------------
    // Customer: pending top-ups.
    // ------------------------------------------------------------------

    public function pending()
    {
        $this->_customer_only();

        $data['page_title']  = gettext('Crypto Top-Ups');
        $data['search_flag'] = true;
        $this->session->set_userdata('advance_search', 0);
        $data['grid_fields'] = $this->crypto_gateway_form->build_pending_grid();
        $data['form_search'] = $this->form->build_serach_form(
            $this->crypto_gateway_form->build_pending_search());
        $this->load->view('view_crypto_pending', $data);
    }

    public function pending_json()
    {
        $accountid = $this->_customer_only();

        $count_all   = $this->crypto_gateway_model->get_pending_list(false, $accountid);
        $paging_data = $this->form->load_grid_config($count_all, $_GET['rp'], $_GET['page']);
        $json_data   = $paging_data['json_paging'];

        $query = $this->crypto_gateway_model->get_pending_list(
            true, $accountid, $paging_data['paging']['start'], $paging_data['paging']['page_no']);

        $grid_fields       = json_decode($this->crypto_gateway_form->build_pending_grid());
        $json_data['rows'] = $this->form->build_grid($query, $grid_fields);
        echo json_encode($json_data);
    }

    public function pending_search()
    {
        $this->_customer_only();

        $ajax_search = $this->input->post('ajax_search', 0);
        if ($this->input->post('advance_search', TRUE) == 1) {
            $this->session->set_userdata('advance_search', $this->input->post('advance_search'));
            $action = $this->input->post();
            unset($action['action'], $action['advance_search']);
            $this->session->set_userdata('pending_search', $action);
        }
        if (@$ajax_search != 1) {
            redirect(base_url() . 'crypto_gateway/pending/');
        }
    }

    public function pending_clearsearchfilter()
    {
        $this->_customer_only();

        $this->session->set_userdata('advance_search', 0);
        $this->session->set_userdata('pending_search', '');
    }

    /**
     * Resume an abandoned checkout: send the customer back to the processor
     * page stored when the charge was opened. Row must belong to the session
     * account and still be OPEN -- the request contributes only the order_ref.
     */
    public function pending_resume($order_ref = '')
    {
        $accountid = $this->_customer_only();

        $row = $this->crypto_gateway_model->get_own_payment($accountid, (string) $order_ref);

        if (empty($row) || $row['status'] !== 'OPEN'
            || $row['redirect_url'] === null || $row['redirect_url'] === '') {
            $this->session->set_flashdata('astpp_danger_alert',
                gettext('That top-up can not be resumed. Start a new one.'));
            redirect(base_url() . 'crypto_gateway/pending/');
        }

        redirect($row['redirect_url']);
    }

    /**
     * Cancel a pending top-up. Releases the collision key the same way expiry
     * does, so the customer is not held against the open cap for 48 hours.
     *
     * Cancelling our row does not cancel the processor's invoice -- most
     * processor APIs cannot -- so money could still arrive for it later. That
     * is the same shape as expiry, and handled the same way: the row survives,
     * a late settlement still credits (recoverable, never silently lost).
     */
    public function pending_cancel($order_ref = '')
    {
        $accountid = $this->_customer_only();

        $done = $this->crypto_gateway_model->cancel_own_payment($accountid, (string) $order_ref);

        if ($done) {
            $this->session->set_flashdata('astpp_errormsg', gettext('Top-up cancelled.'));
        } else {
            $this->session->set_flashdata('astpp_danger_alert',
                gettext('That top-up could not be cancelled.'));
        }
        redirect(base_url() . 'crypto_gateway/pending/');
    }

    // ------------------------------------------------------------------
    // Admin: payments grid, doubling as the review queue.
    // ------------------------------------------------------------------

    public function payments()
    {
        $this->_admin_only();

        $data['username']    = $this->session->userdata('user_name');
        $data['page_title']  = gettext('Crypto Payments');
        $data['search_flag'] = true;
        $this->session->set_userdata('advance_search', 0);
        $this->session->set_userdata('payments_search', 0);
        $data['grid_fields'] = $this->crypto_gateway_form->build_payments_grid();
        $data['form_search'] = $this->form->build_serach_form(
            $this->crypto_gateway_form->build_payments_search());
        $this->load->view('view_crypto_payments', $data);
    }

    public function payments_json()
    {
        $this->_admin_only();

        $count_all   = $this->crypto_gateway_model->get_payments_list(false);
        $paging_data = $this->form->load_grid_config($count_all, $_GET['rp'], $_GET['page']);
        $json_data   = $paging_data['json_paging'];

        $query = $this->crypto_gateway_model->get_payments_list(
            true, $paging_data['paging']['start'], $paging_data['paging']['page_no']);

        $grid_fields       = json_decode($this->crypto_gateway_form->build_payments_grid());
        $json_data['rows'] = $this->form->build_grid($query, $grid_fields);
        echo json_encode($json_data);
    }

    public function payments_search()
    {
        $this->_admin_only();

        $ajax_search = $this->input->post('ajax_search', 0);
        if ($this->input->post('advance_search', TRUE) == 1) {
            $this->session->set_userdata('advance_search', $this->input->post('advance_search'));
            $action = $this->input->post();
            unset($action['action'], $action['advance_search']);
            $this->session->set_userdata('payments_search', $action);
        }
        if (@$ajax_search != 1) {
            redirect(base_url() . 'crypto_gateway/payments/');
        }
    }

    public function payments_clearsearchfilter()
    {
        $this->_admin_only();

        $this->session->set_userdata('advance_search', 0);
        $this->session->set_userdata('payments_search', '');
    }

    /**
     * Mark a flagged row reviewed: who and when, nothing else. The flag
     * (review_reason) is kept -- it is the record of WHY the row needed eyes;
     * reviewed_at is what clears it from the queue.
     */
    public function payments_review($id = '')
    {
        $this->_admin_only();

        $who  = (string) $this->session->userdata('user_name');
        $done = $this->crypto_gateway_model->mark_reviewed((int) $id, $who);

        if ($done) {
            $this->session->set_flashdata('astpp_errormsg', gettext('Marked as reviewed.'));
        } else {
            $this->session->set_flashdata('astpp_danger_alert',
                gettext('Nothing to review on that payment.'));
        }
        redirect(base_url() . 'crypto_gateway/payments/');
    }
}
