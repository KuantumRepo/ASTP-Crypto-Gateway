<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- admin settings and health.
 *
 * ASTPP has no global auth hook; every controller guards itself inline. This
 * page holds processor secrets and an attestation switch that decides whether
 * credits may rest on a processor's unverified word, so "logged in" is not a
 * strong enough gate.
 *
 * SUPER-ADMIN ONLY, checked positively here. We do NOT lean on ASTPP's module
 * ACL for the who-decision: permission.php:75 uses assignment (=) where it
 * means comparison (==), so for a reseller the grant test is always true, and a
 * reseller reaches any module whose menu id happens to sit in its (dangling,
 * over-provisioned) seed permission list -- which on a stock install includes
 * this page. That is fail-open, on every install. The rule this add-on follows
 * after finding it: every controller states its own positive role requirement
 * and trusts nothing else. Sub-admin (userlevel 2) is deliberately NOT admitted
 * -- wiring that up means populating the per-account permissions record, a
 * decision to take when it is actually needed, not half-made here.
 *
 * The health panel exists because the webhook's constant-response guarantee
 * depends on a php.ini setting that lives outside this add-on's control. A
 * guarantee that can be switched off by an unrelated deployment decision, with
 * no symptom an operator would ever see, is not a guarantee. So the condition
 * is checked at runtime and reported where someone will read it.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Cryptosettings extends MX_Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->load->helper('template_inheritance');
        $this->load->library('session');
        $this->load->database();

        require_once APPPATH . 'modules/crypto_gateway/libraries/Crypto_processor_factory.php';

        if ($this->session->userdata('user_login') == FALSE) {
            redirect(base_url() . '/astpp/login');
        }

        // Super-admin only. userlevel_logintype is the raw account type the
        // session was opened with (-1 for super-admin); anything else -- customer,
        // provider, reseller, sub-admin -- is bounced. Positive check by design:
        // see the class docstring for why the menu ACL cannot be trusted here.
        if ((string) $this->session->userdata('userlevel_logintype') !== '-1') {
            redirect(base_url() . 'dashboard/');
        }
    }

    /** Settings this add-on owns, all stored in ASTPP's `system` table. */
    private function _keys()
    {
        return Crypto_processor_factory::setting_keys();
    }

    public function index()
    {
        $settings = $this->_settings();

        // Field names the last save refused, echoed back so a rejected value
        // is a visible event, not a silent keep-the-old-one. Names only, from
        // our own whitelist -- never attacker text.
        $invalid = array();
        foreach (explode(',', (string) $this->input->get('invalid')) as $f) {
            if (in_array($f, $this->_keys(), true)) {
                $invalid[] = $f;
            }
        }

        $data = array(
            'health'     => $this->_health(),
            'settings'   => $settings,
            'processors' => Crypto_processor_factory::available(),
            'accepted'   => Crypto_processor_factory::accepted_bases($settings),
            'saved'      => (bool) $this->input->get('saved'),
            'invalid'    => $invalid,
        );

        // Full-width admin page (extends master.php only), like the grid
        // screens. It is NOT a systems/configuration group, so it must not use
        // left_panel_setting_master -- that template renders the systems-config
        // tab sidebar and expects a $group_title, and grafting our page onto it
        // was what made the settings page look "mixed into the configuration
        // page" on a real install.
        $this->load->view('view_crypto_settings', $data);
    }

    public function save()
    {
        $processor = (string) $this->input->post('crypto_processor');

        // Only names an operator may actually SELECT. available() excludes the
        // test stub in production, so a crafted POST cannot store it either --
        // anything not selectable disables the gateway rather than being saved.
        $selectable = Crypto_processor_factory::available();
        if ($processor !== '' && !isset($selectable[$processor])) {
            $processor = '';
        }

        $this->db->query('UPDATE `system` SET value = ? WHERE name = ?',
            array($processor, 'crypto_processor'));

        // Empty means "leave it alone", so opening this page and saving cannot
        // silently blank a credential. Rotating means typing the new one.
        foreach (array('crypto_webhook_secret', 'crypto_paymento_api_key', 'crypto_nowpayments_api_key') as $k) {
            $v = (string) $this->input->post($k);
            if ($v !== '') {
                $this->db->query('UPDATE `system` SET value = ? WHERE name = ?', array($v, $k));
            }
        }

        // Stored as exactly '1' or '0'. The factory accepts only '1', so an
        // unchecked box or any stray value fails safe.
        $attest = $this->input->post('crypto_accept_attestation') === '1' ? '1' : '0';
        $this->db->query('UPDATE `system` SET value = ? WHERE name = ?',
            array($attest, 'crypto_accept_attestation'));

        // Same '1'/'0' contract. The factory switches to the processor's sandbox
        // host only on exactly '1'. Without this handler there was no way to turn
        // sandbox mode on from the UI at all -- it had to be set in SQL.
        $sandbox = $this->input->post('crypto_sandbox') === '1' ? '1' : '0';
        $this->db->query('UPDATE `system` SET value = ? WHERE name = ?',
            array($sandbox, 'crypto_sandbox'));

        // The other two switches, same contract.
        foreach (array('crypto_fee_paid_by_user', 'crypto_review_notify') as $k) {
            $v = $this->input->post($k) === '1' ? '1' : '0';
            $this->db->query('UPDATE `system` SET value = ? WHERE name = ?', array($v, $k));
        }

        // The numeric knobs. This page exists as their save path because
        // ASTPP's own settings-grid edit popup is a silent no-op (its handler
        // updates `WHERE name = <numeric id>`, matches nothing, and reports
        // success) -- an operator changed the minimum top-up there and nothing
        // moved. Values are validated here and an invalid one is REFUSED
        // loudly (named in the redirect), never silently kept or coerced.
        $invalid = array();
        $numeric = array(
            //                        pattern                     empty allowed
            'crypto_min_topup'       => array('/^\d{1,10}(\.\d{1,5})?$/', false),
            'crypto_max_topup'       => array('/^\d{1,10}(\.\d{1,5})?$/', true),
            'crypto_markup_percent'  => array('/^\d{1,3}(\.\d{1,5})?$/',  false),
            'crypto_quote_lifetime'  => array('/^[1-9]\d{0,5}$/',         false),
            'crypto_reconcile_batch' => array('/^[1-9]\d{0,3}$/',         false),
        );
        $clean = array();
        foreach ($numeric as $k => $rule) {
            $v = $this->input->post($k);
            if ($v === null) {
                continue; // field not on the submitted form: leave it alone
            }
            $v = trim((string) $v);
            if ($v === '' ? !$rule[1] : !preg_match($rule[0], $v)) {
                $invalid[] = $k;
                continue;
            }
            $clean[$k] = $v;
        }

        // Cross-field: a ceiling below the floor would make every top-up
        // amount invalid at once. Refuse the pair rather than store a trap.
        if (isset($clean['crypto_min_topup'], $clean['crypto_max_topup'])
            && $clean['crypto_max_topup'] !== ''
            && bccomp($clean['crypto_max_topup'], $clean['crypto_min_topup'], 5) < 0) {
            $invalid[] = 'crypto_max_topup';
            unset($clean['crypto_max_topup']);
        }

        foreach ($clean as $k => $v) {
            $this->db->query('UPDATE `system` SET value = ? WHERE name = ?', array($v, $k));
        }

        $suffix = empty($invalid) ? '' : '&invalid=' . implode(',', $invalid);
        redirect(base_url() . 'crypto_gateway/cryptosettings/index?saved=1' . $suffix);
    }

    // ------------------------------------------------------------------

    private function _settings()
    {
        $keys = $this->_keys();
        $out  = array();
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

    /**
     * Runtime health of the things that cannot be guaranteed by code alone.
     *
     * @return array of ['level' => ok|warn|critical, 'title', 'detail', 'fix']
     */
    private function _health()
    {
        $out = array();

        // ---- Required PHP extensions -------------------------------------
        //
        // bcmath and cURL are not PHP core and are NOT installed by ASTPP's own
        // installer, so a stock host can lack them -- and the add-on cannot
        // function without them. A real Debian 11 install fatalled the top-up
        // page with "Call to undefined function bccomp()"; it only worked in
        // Docker because that image happens to install bcmath. Checked first:
        // if this is red, nothing else about the gateway can work.
        $missing_ext = array();
        foreach (Crypto_processor_factory::required_extensions() as $ext) {
            if (function_exists($ext['fn'])) {
                continue;
            }
            $missing_ext[] = $ext['ext'];
            $out[] = array(
                'level'  => 'critical',
                'title'  => 'Required PHP extension missing: ' . $ext['ext'],
                'detail' => 'The PHP ' . $ext['ext'] . ' extension is not loaded -- ' . $ext['why']
                    . ' ASTPP\'s installer does not install it, so a stock host can be missing it.',
                'fix'    => 'sudo apt-get install ' . $ext['pkg']
                    . ' , then restart PHP (php-fpm or apache2) and reload this page.',
            );
        }
        if (empty($missing_ext)) {
            $names = array();
            foreach (Crypto_processor_factory::required_extensions() as $ext) {
                $names[] = $ext['ext'];
            }
            $out[] = array(
                'level'  => 'ok',
                'title'  => 'Required PHP extensions are loaded',
                'detail' => implode(', ', $names) . ' present. These are not PHP core and'
                    . ' are not installed by ASTPP, so they are verified here rather than assumed.',
                'fix'    => '',
            );
        }

        // ---- The constant-response guarantee -----------------------------
        //
        // Two independent facts decide this, and they fail differently:
        //
        //   output_buffering   the php.ini setting, the real fix
        //   early buffer       this add-on's mitigation, which is only loaded
        //                      if ASTPP's getcwd()-based addon scan found it
        //
        // Reporting only the first would call a deployment healthy while its
        // mitigation had silently stopped loading.
        $ob        = (int) ini_get('output_buffering');
        $mitigated = defined('CRYPTO_GATEWAY_EARLY_BUFFER');

        if ($ob > 0) {
            $out[] = array(
                'level'  => 'ok',
                'title'  => 'Webhook response is constant',
                'detail' => 'output_buffering is ' . $ob . '. The webhook controller'
                    . ' sets its own headers, so a correct signature guess is'
                    . ' indistinguishable from a wrong one.',
                'fix'    => '',
            );
        } elseif ($mitigated) {
            $out[] = array(
                'level'  => 'warn',
                'title'  => 'Webhook response is constant, but only by mitigation',
                'detail' => 'output_buffering is 0. ASTPP emits stray bytes during'
                    . ' bootstrap -- application/hooks/router.php ends with a newline'
                    . ' after its closing tag -- which would commit PHP default headers'
                    . ' before the webhook controller runs. This add-on starts an output'
                    . ' buffer early enough to absorb them, and that mitigation is'
                    . ' currently loaded, so the endpoint is behaving correctly.'
                    . ' It is a mitigation, not a fix: anything that emits output before'
                    . ' CodeIgniter bootstraps -- an auto_prepend_file, a byte-order mark'
                    . ' added to a core file by an editor, a startup warning with'
                    . ' display_errors on -- would defeat it silently.',
                'fix'    => 'Set output_buffering = 4096 in php.ini and restart PHP.'
                    . ' That is the value php.ini-production ships with.',
            );
        } else {
            $out[] = array(
                'level'  => 'critical',
                'title'  => 'Webhook responses are NOT indistinguishable',
                'detail' => 'output_buffering is 0 and this add-on\'s early output buffer'
                    . ' is not loaded. ASTPP\'s stray bootstrap output is being flushed'
                    . ' before the webhook controller can set its headers, so the endpoint'
                    . ' is answering with PHP\'s defaults and a whitespace body. An attacker'
                    . ' probing the endpoint may be able to tell a correct signature from'
                    . ' an incorrect one. Check the web server error log for'
                    . ' "headers already sent when answering webhook".',
                'fix'    => 'Set output_buffering = 4096 in php.ini and restart PHP.'
                    . ' Also confirm application/config/addons/crypto_gateway/constants.php'
                    . ' exists and is readable -- ASTPP locates it relative to the'
                    . ' process working directory, so an unusual startup directory'
                    . ' prevents it from loading.',
            );
        }

        // ---- Configuration ------------------------------------------------
        $settings = $this->_settings();

        if ($settings['crypto_processor'] === '') {
            $out[] = array(
                'level'  => 'warn',
                'title'  => 'No payment processor selected',
                'detail' => 'The gateway is inert. Inbound webhooks are accepted and'
                    . ' discarded without crediting anything.',
                'fix'    => 'Choose a processor below.',
            );
        } elseif (!isset(Crypto_processor_factory::available()[$settings['crypto_processor']])) {
            // The stored processor is not one a human may select here -- in
            // practice the test stub ('stub'), whose create_charge returns an
            // about:blank redirect that dead-ends the customer at the top-up
            // step. A charge is "created" and the row goes OPEN, but the browser
            // goes nowhere, so pending slots fill and nothing can be paid.
            $out[] = array(
                'level'  => 'critical',
                'title'  => 'Active processor is not usable by customers ('
                    . htmlspecialchars($settings['crypto_processor'], ENT_QUOTES, 'UTF-8') . ')',
                'detail' => 'The configured processor is the testing stub (or another'
                    . ' name no adapter offers for real use). It cannot complete a'
                    . ' top-up: "Next" redirects to about:blank, the charge is never'
                    . ' really opened, and the customer is stranded while pending'
                    . ' slots fill. No customer can top up in this state.',
                'fix'    => 'Select NOWPayments below (with its API key and, for a'
                    . ' sandbox key, "Use Processor Sandbox" turned on) and Save.',
            );
        }

        // ---- What "confirmed" rests on -----------------------------------
        //
        // Given the same prominence as the buffering check, and for the same
        // reason: it is a security property that an unrelated configuration
        // choice can weaken, where the weakened state looks exactly like the
        // strong one from the outside.
        $attesting = Crypto_processor_factory::accepted_bases($settings);
        $accepts_word = in_array(
            Crypto_payment_state::BASIS_PROCESSOR_ATTESTATION, $attesting, true);

        $active      = $settings['crypto_processor'];
        $active_basis = Crypto_processor_factory::basis_for($active);
        $is_attested = ($active_basis === Crypto_payment_state::BASIS_PROCESSOR_ATTESTATION);

        if (!$accepts_word) {
            $out[] = array(
                'level'  => 'ok',
                'title'  => 'Credits require verified on-chain confirmations',
                'detail' => 'A payment is credited only when the processor supplies'
                    . ' per-transaction confirmation counts that we check ourselves'
                    . ' against its own stated requirement. A processor\'s unverified'
                    . ' word is not accepted.'
                    . ($is_attested
                        ? ' The selected processor (' . $active . ') publishes no confirmation'
                          . ' data, so it cannot satisfy this and will never credit anything'
                          . ' while this setting is off.'
                        : ''),
                'fix'    => '',
            );
        } else {
            $out[] = array(
                'level'  => 'warn',
                'title'  => 'Credits may rest on the processor\'s unverified word',
                'detail' => 'Crediting on processor attestation is switched ON. Processors'
                    . ' that publish no confirmation data can credit a balance on their own'
                    . ' assertion that a payment settled, which we cannot check.'
                    . ($is_attested
                        ? ' The selected processor (' . $active . ') is one of them, so'
                          . ' its credits rest on this.'
                        : ' The selected processor (' . $active . ') supplies verifiable'
                          . ' confirmations, so its credits do not currently rely on this.')
                    . ' Every credit records which basis it used, so attested and'
                    . ' chain-verified credits remain distinguishable afterwards.',
                'fix'    => 'Turn off "Credit on processor attestation" below unless this'
                    . ' deployment deliberately accepts that trade-off.',
            );
        }

        // ---- Webhook delivery counts, last 24h -----------------------------
        //
        // A visible number, so a spike of failures is noticeable without
        // reading the web-server error log. Exceptions and a surge of
        // unverified deliveries are the two shapes worth seeing.
        $win = $this->db->query(
            "SELECT COUNT(*) AS total,"
            . " SUM(outcome = 'exception') AS exceptions,"
            . " SUM(outcome = 'unverified') AS unverified,"
            . " SUM(outcome = 'second_settlement') AS second_settlements"
            . " FROM crypto_webhook_event WHERE received_at > NOW() - INTERVAL 24 HOUR");

        if (is_object($win) && $win->num_rows()) {
            $r    = $win->row();
            $exc  = (int) $r->exceptions;
            $unv  = (int) $r->unverified;
            $ss   = (int) $r->second_settlements;
            $tot  = (int) $r->total;

            // Exceptions or second settlements are always worth surfacing;
            // a large share of unverified deliveries suggests a wrong secret
            // or someone probing.
            $level = ($exc > 0 || $ss > 0) ? 'warn' : 'ok';
            if ($tot > 0 && $unv > ($tot / 2) && $unv >= 5) {
                $level = 'warn';
            }

            $out[] = array(
                'level'  => $level,
                'title'  => 'Webhook deliveries in the last 24h: ' . $tot,
                'detail' => $exc . ' exception(s), ' . $unv . ' unverified, '
                    . $ss . ' second settlement(s). Exceptions and second'
                    . ' settlements need attention; a large share of unverified'
                    . ' deliveries suggests a wrong signing secret or probing.'
                    . ' Full detail is in crypto_webhook_event and the error log.',
                'fix'    => ($exc > 0 || $ss > 0)
                    ? 'Review Billing > Crypto Payments and the error log.' : '',
            );
        }

        if ($settings['crypto_webhook_secret'] === '') {
            $out[] = array(
                'level'  => 'critical',
                'title'  => 'No webhook signing secret configured',
                'detail' => 'Callbacks cannot be authenticated, so none will ever be'
                    . ' acted on. No payment can be credited automatically.',
                'fix'    => 'Paste the signing secret issued by the processor below.',
            );
        }

        // ---- The two crons the alerting chain rides on ---------------------
        //
        // Unverified-delivery digests and review digests are queued by the
        // reconcile sweep and delivered by ASTPP's broadcast-email cron. With
        // either one off, a failing webhook is silent again -- which is
        // exactly how the first live payment sat uncredited for hours in
        // 2026-08. Disabled is therefore CRITICAL here, not a footnote in an
        // install document.
        $cron = $this->db->query(
            "SELECT status FROM cron_settings WHERE name = 'Crypto Reconcile' LIMIT 1");
        if (!is_object($cron) || !$cron->num_rows() || (int) $cron->row()->status !== 1) {
            $out[] = array(
                'level'  => 'critical',
                'title'  => 'Reconcile cron is ' . (is_object($cron) && $cron->num_rows() ? 'disabled' : 'missing'),
                'detail' => 'Dropped-delivery recovery, quote expiry, review digests'
                    . ' and unverified-callback alerts all run from this cron. While'
                    . ' it is off, a callback that fails signature verification is'
                    . ' recorded but NOBODY IS TOLD, and a lost delivery is never'
                    . ' retried.',
                'fix'    => 'Enable the "Crypto Reconcile" job under Settings > Cron'
                    . ' (it ships enabled as of 1.0.1).',
            );
        }

        $mailer = $this->db->query(
            "SELECT status FROM cron_settings WHERE file_path LIKE '%broadcastemail/broadcast_email%' LIMIT 1");
        if (is_object($mailer) && $mailer->num_rows() && (int) $mailer->row()->status !== 1) {
            $out[] = array(
                'level'  => 'critical',
                'title'  => 'Email broadcast cron is disabled',
                'detail' => 'Alert emails (review flags, unverified callbacks) are'
                    . ' queued into mail_details but never sent while this cron is'
                    . ' off. The queue grows and the alarm stays silent.',
                'fix'    => 'Enable ASTPP\'s email broadcast job under Settings > Cron.',
            );
        }

        return $out;
    }
}
