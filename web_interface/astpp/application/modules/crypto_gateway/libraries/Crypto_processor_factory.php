<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

require_once dirname(__FILE__) . '/Crypto_processor.php';

/**
 * Crypto Gateway -- processor registry.
 *
 * ---------------------------------------------------------------------------
 * Why this exists
 * ---------------------------------------------------------------------------
 *
 * The webhook controller used to resolve adapters with a switch on the
 * processor name. That made "add a second processor" mean editing the webhook
 * controller, which breaks the rule the abstraction exists to serve: adding or
 * switching a processor must be one new class and nothing else.
 *
 * Registering an adapter is now one entry in $registry below, in this file,
 * next to the class it names. Nothing in the webhook, the credit path, the
 * customer flow, or any other adapter changes.
 *
 * ---------------------------------------------------------------------------
 * The name comes from the database. It never becomes a path.
 * ---------------------------------------------------------------------------
 *
 * crypto_processor is an admin-editable row in ASTPP's `system` table, so its
 * value is untrusted input for this purpose -- an operator typo, a compromised
 * admin session, or a SQL injection anywhere else in ASTPP could put arbitrary
 * text there. If that text were interpolated into a filename, this class would
 * be a local file include primitive.
 *
 * It is not, and the reason is structural rather than a matter of filtering:
 * the supplied name is only ever used as an ARRAY KEY LOOKUP against the
 * literal keys below. A name that is not an exact key returns NULL. Filenames
 * and class names are constants written out in this file -- they are never
 * derived from, concatenated with, or templated from the input. There is no
 * string in this class that both contains a path and touches the caller's
 * value. Sanitising input would be the weaker guarantee; not using it is the
 * stronger one.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */
class Crypto_processor_factory
{
    /**
     * The allowlist. Keys are the only accepted values of the crypto_processor
     * setting; every path and class name here is a literal.
     *
     * 'basis' is what the adapter can offer, restated here so the settings page
     * can show an operator which processors rest on the processor's word
     * without having to construct one. Adapters report the same value through
     * capabilities(), and the test suite asserts the two agree -- a duplicated
     * fact that can drift is worth having only if something checks it.
     */
    private static $registry = array(
        'stub' => array(
            'file'       => 'Stub_processor.php',
            'class'      => 'Stub_processor',
            'label'      => 'Stub (testing only, never contacts a network)',
            'basis'      => Crypto_payment_state::BASIS_CHAIN_EVIDENCE,
            'production' => false,   // test double: never selectable in production
        ),
        'paymento' => array(
            'file'       => 'Paymento_processor.php',
            'class'      => 'Paymento_processor',
            'label'      => 'Paymento',
            'basis'      => Crypto_payment_state::BASIS_CHAIN_EVIDENCE,
            'production' => false,   // dropped: interface proof only, untested vs live (DECISIONS 24)
        ),
        'nowpayments' => array(
            'file'       => 'Nowpayments_processor.php',
            'class'      => 'Nowpayments_processor',
            'label'      => 'NOWPayments',
            'basis'      => Crypto_payment_state::BASIS_PROCESSOR_ATTESTATION,
            'production' => true,    // the one production-ready processor
        ),
    );

    /**
     * Processors an operator may SELECT, for the settings dropdown and the
     * per-processor table.
     *
     * The stub is a TEST double: its create_charge returns an about:blank
     * "redirect" that dead-ends a real customer's top-up. It must never be
     * selectable in production, so it is offered only when the harness is active
     * (the slice tests set crypto_processor directly in SQL and do not rely on
     * it appearing here). is_known()/create() still accept 'stub' so a
     * harness-configured webhook keeps working -- this only governs what a human
     * can pick. Selecting the stub in production was exactly the misconfiguration
     * that made every "Next" land on about:blank.
     */
    public static function available()
    {
        // Under the harness the tests may drive stub/paymento, so expose all.
        if (getenv('CRYPTO_GATEWAY_HARNESS') === '1') {
            return self::$registry;
        }
        // In production only processors flagged production-ready are offered --
        // today that is NOWPayments alone. This keeps the test stub (about:blank
        // checkout) and the dropped Paymento adapter out of the operator's
        // dropdown, so neither can be selected by mistake.
        $out = array();
        foreach (self::$registry as $name => $entry) {
            if (!empty($entry['production'])) {
                $out[$name] = $entry;
            }
        }
        return $out;
    }

    /** @return bool True only for an exact allowlist key. */
    public static function is_known($name)
    {
        return is_string($name) && isset(self::$registry[$name]);
    }

    /**
     * What a processor's confirmations rest on, without building one.
     *
     * @return string A BASIS_* value; BASIS_NONE for an unknown name.
     */
    public static function basis_for($name)
    {
        return self::is_known($name)
            ? self::$registry[$name]['basis']
            : Crypto_payment_state::BASIS_NONE;
    }

    /**
     * Build the named adapter.
     *
     * @param  string $name     Value of the crypto_processor setting.
     * @param  array  $settings All add-on settings, as name => value.
     * @return Crypto_processor|null NULL when the name is not on the allowlist.
     */
    public static function create($name, array $settings = array())
    {
        if (!self::is_known($name)) {
            return null;
        }

        // $entry's file and class are literals from this file. $name has served
        // its entire purpose above, as a key.
        $entry = self::$registry[$name];

        require_once dirname(__FILE__) . '/' . $entry['file'];

        $class = $entry['class'];
        if (!class_exists($class)) {
            log_message('error', 'crypto_gateway: adapter class missing: ' . $class);
            return null;
        }

        return new $class(array(
            // Paymento and NOWPayments both issue the signing secret separately
            // from the API key, which is what makes rotation possible without a
            // deployment. OxaPay reuses the API key as the secret; an adapter
            // for it would simply read the same value twice.
            'secret'  => isset($settings['crypto_webhook_secret'])
                ? (string) $settings['crypto_webhook_secret'] : '',
            'api_key' => self::_api_key_for($name, $settings),

            // Without this the webhook's adapter talked to the LIVE API while
            // holding a sandbox key, and every fetch_state threw 403
            // INVALID_API_KEY. The symptom was silent: verification succeeded,
            // the exception was swallowed into a constant 200, and the tests
            // that assert "nothing was credited" passed -- for the wrong
            // reason. There was simply no way to configure sandbox mode, and
            // nothing noticed because no test asserted the payment was
            // EVALUATED rather than merely not credited.
            //
            // Adapters with no sandbox of their own ignore this.
            'sandbox' => isset($settings['crypto_sandbox'])
                && trim((string) $settings['crypto_sandbox']) === '1',

            // Policy: the customer bears every processor cost. Fee-shifting is
            // requested at charge creation, so it rides through the factory
            // like the other per-deployment facts. Default ON -- both when the
            // row says '1' and when the row does not exist yet (a database
            // from before 1.0.1): absorbing fees must be the explicit choice,
            // not the accident of a missed upgrade step. Exactly '0' disables.
            // Adapters without a fee-bearer knob ignore this.
            'fee_paid_by_user' => !isset($settings['crypto_fee_paid_by_user'])
                || trim((string) $settings['crypto_fee_paid_by_user']) !== '0',
        ));
    }

    /**
     * Which stored credential is this processor's API key.
     *
     * Per-processor rather than shared: an operator switching processors must
     * not have the previous processor's key silently handed to the new one, and
     * switching back should not mean re-entering a key that was never wrong.
     */
    private static function _api_key_for($name, array $settings)
    {
        $map = array(
            'paymento'    => 'crypto_paymento_api_key',
            'nowpayments' => 'crypto_nowpayments_api_key',
        );

        if (!isset($map[$name])) {
            return '';
        }

        $key = $map[$name];
        return isset($settings[$key]) ? (string) $settings[$key] : '';
    }

    /**
     * Confirmation bases this deployment is willing to credit on.
     *
     * Chain evidence always. Attestation only when an admin has explicitly
     * turned it on, because the default must never be the weaker one -- a
     * guarantee that silently downgrades on someone else's deployment is the
     * same failure shape as an output_buffering setting nobody noticed.
     *
     * @return array
     */
    public static function accepted_bases(array $settings)
    {
        $accepted = array(Crypto_payment_state::BASIS_CHAIN_EVIDENCE);

        $opt_in = isset($settings['crypto_accept_attestation'])
            ? trim((string) $settings['crypto_accept_attestation']) : '';

        // Exactly '1'. Not truthiness: '0', '', 'false' and 'no' must all mean
        // no, and a stray value must fail safe rather than enable.
        if ($opt_in === '1') {
            $accepted[] = Crypto_payment_state::BASIS_PROCESSOR_ATTESTATION;
        }

        return $accepted;
    }

    /** Every setting the add-on owns. One place, so nothing is read piecemeal. */
    public static function setting_keys()
    {
        return array(
            'crypto_processor',
            'crypto_webhook_secret',
            'crypto_paymento_api_key',
            'crypto_nowpayments_api_key',
            'crypto_accept_attestation',
            'crypto_sandbox',
            'crypto_fee_paid_by_user',
            // The operational knobs. These were missing from this list -- and
            // from the add-on settings page -- which left them editable only
            // through ASTPP's own configuration surfaces, one of which
            // (the settings-grid edit popup) silently updates NOTHING: its
            // save handler filters `WHERE name = <numeric row id>`, reports
            // success, and matches zero rows. An operator changed the minimum
            // top-up there and the database never moved. The add-on page now
            // owns every one of these, with a save handler that is tested.
            'crypto_min_topup',
            'crypto_max_topup',
            'crypto_markup_percent',
            'crypto_quote_lifetime',
            'crypto_reconcile_batch',
            'crypto_review_notify',
        );
    }

    /**
     * PHP extensions this add-on HARD-depends on that are NOT guaranteed by PHP
     * core and are NOT installed by ASTPP's own installer. This is the single
     * source of truth: the settings health panel checks each one at runtime and
     * shows CRITICAL with the apt command when it is missing, and the extension
     * audit test (tests/run_slice12.sh) asserts the add-on calls nothing from an
     * extension outside this list plus the always-available core and ASTPP's own
     * baseline (gettext).
     *
     * bcmath is the one that bit a real Debian 11 install: every quote, credit
     * and settlement amount goes through bccomp/bcadd/bcsub, and a stock ASTPP
     * box has no bcmath -- the top-up page died with "Call to undefined function
     * bccomp()". It only worked in Docker because that image installs it.
     *
     * 'fn' is a sentinel function the extension defines; 'pkg' is the Debian
     * package. Versioned packages (php8.1-bcmath) also work -- the metapackage is
     * given because it is version-agnostic.
     *
     * @return array of ['ext','fn','pkg','why']
     */
    public static function required_extensions()
    {
        return array(
            array('ext' => 'bcmath', 'fn' => 'bccomp',   'pkg' => 'php-bcmath',
                  'why' => 'every quote, credit and settlement amount is computed with bcmath; without it the top-up page fatals on bccomp().'),
            array('ext' => 'curl',   'fn' => 'curl_init', 'pkg' => 'php-curl',
                  'why' => 'the processor adapters reach the payment API over cURL; without it no charge can be created and no state fetched.'),
        );
    }
}
