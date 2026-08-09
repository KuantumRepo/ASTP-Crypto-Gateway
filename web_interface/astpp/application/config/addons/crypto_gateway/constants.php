<?php

if (!defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/**
 * Crypto Gateway -- earliest-possible output buffer for the webhook endpoint.
 *
 * ---------------------------------------------------------------------------
 * Why this file exists
 * ---------------------------------------------------------------------------
 *
 * The webhook endpoint answers every request with a byte-identical response, so
 * that a correct signature guess is indistinguishable from a wrong one. That
 * requires the controller to set its own headers, which requires that nothing
 * has been sent yet.
 *
 * ASTPP's bootstrap emits stray bytes before any controller exists:
 * application/hooks/router.php ends with a newline AFTER its closing tag, and
 * application/config/hooks.php carries trailing whitespace. With PHP's
 * output_buffering off, those bytes flush immediately, headers_sent() becomes
 * true, and the controller can no longer control its own response -- it falls
 * back to Content-type: text/html and a whitespace body.
 *
 * Those are core files. The add-on cannot fix them at source, and must not
 * overlay them: the installer records overlaid paths for deletion, so an
 * overlay would delete the core file on uninstall.
 *
 * ---------------------------------------------------------------------------
 * Why constants.php, and not hooks.php
 * ---------------------------------------------------------------------------
 *
 * ASTPP scans application/config/addons/<name>/ for constants.php, hooks.php
 * and routes.php (application/config/constants.php:113, hooks.php:54,
 * routes.php:81). Of those, constants.php is included earliest, and the
 * difference matters:
 *
 *   CodeIgniter.php:65   require config/constants.php   <-- THIS FILE
 *   CodeIgniter.php:125  load_class('Hooks')            -- includes config/hooks.php
 *   CodeIgniter.php:132  _call_hook('pre_system')       -- includes hooks/router.php
 *   CodeIgniter.php:139  load_class('Config')           -- includes config/config.php
 *
 * A pre_system hook runs at line 132 and so cannot catch the trailing
 * whitespace of config/hooks.php itself, which is emitted at line 125. This
 * file runs at line 65, ahead of every known source of stray output. Measured:
 * it catches all 3 bytes. See tests/README.md.
 *
 * Nothing before line 65 emits anything -- index.php, system/core/Common.php
 * and the first 112 lines of config/constants.php all open with <?php and never
 * close -- so this is the earliest useful point, and it is early enough.
 *
 * ---------------------------------------------------------------------------
 * Scope and behaviour
 * ---------------------------------------------------------------------------
 *
 * Deliberately confined to the webhook path. This file is loaded on EVERY
 * request, and buffering the entire application would change behaviour far
 * beyond this add-on -- ASTPP streams CSV exports and PDF invoices, and holding
 * those in memory is a real cost for no benefit. Only the endpoint that needs
 * the guarantee gets the buffer.
 *
 * The 4096-byte chunk size mirrors output_buffering = 4096 exactly: the buffer
 * flushes itself once it exceeds that, so this can never hold a large response
 * in memory. The webhook's own output is empty and the stray bytes number 3, so
 * the threshold is never reached on the path that matters.
 *
 * THIS IS A MITIGATION, NOT A REPLACEMENT for the php.ini setting. It cannot
 * help if output has already been sent by something loading before
 * CodeIgniter.php:65 -- an auto_prepend_file, a php.ini error, or a BOM added
 * to a core file by an editor would all defeat it. The admin settings page
 * checks output_buffering at runtime and warns when it is off, so a deployment
 * relying on this mitigation alone is told so rather than degrading silently.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */

/**
 * Proof of life, defined unconditionally.
 *
 * ASTPP finds this file by scanning getcwd()."/application/config/addons"
 * (application/config/constants.php:113). getcwd() is the docroot under the
 * usual SAPIs, but nothing guarantees it, and if it ever is not, this file is
 * simply never included -- the mitigation would vanish with no symptom. The
 * admin settings page reads this constant to tell "the buffer is in place" from
 * "the buffer never loaded", which are otherwise indistinguishable from inside
 * the application.
 */
define('CRYPTO_GATEWAY_EARLY_BUFFER', '1.0.0');

/**
 * Only the webhook path. Matching on the request URI is crude, but the only
 * consequence of a false positive is an output buffer, so there is nothing here
 * worth spoofing.
 */
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_URI'])
    && strpos($_SERVER['REQUEST_URI'], 'crypto_gateway/cryptowebhook') !== false) {

    // If output_buffering is already on, a buffer exists and doing this again
    // adds nothing.
    if (ob_get_level() === 0) {
        ob_start(null, 4096);
    }
}
