<?php
/**
 * Crypto Gateway -- PHP extension dependency audit (slice 12, part A).
 *
 * The bug this exists to prevent: the add-on hard-depends on bcmath (every
 * quote/credit/settlement amount is bccomp/bcadd/bcsub), bcmath is NOT PHP core
 * and NOT installed by ASTPP's own installer, and nothing declared or checked
 * that dependency. A stock Debian 11 box fatalled the top-up page with "Call to
 * undefined function bccomp()"; it only worked in Docker because that image
 * happens to install bcmath.
 *
 * This scans every SHIPPED add-on PHP file for calls to functions from
 * NON-core extensions, and asserts each one is either:
 *   - declared in Crypto_processor_factory::required_extensions() (bcmath, curl),
 *     which the settings health panel checks at runtime, OR
 *   - part of ASTPP's own baseline (gettext -- ASTPP calls it everywhere), OR
 *   - guarded by a function_exists() fallback in the same file (mbstring).
 * Anything else -- gmp, ctype, iconv, intl, gd, posix, ... -- is an undeclared
 * dependency and fails here, forcing it to be declared+checked or replaced with
 * a core equivalent.
 *
 * Usage: php ext_audit_probe.php <module-dir> <factory.php>
 * Exit:  0 clean, 1 on any undeclared/unguarded dependency.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$MODULE  = $argv[1] ?? '';
$FACTORY = $argv[2] ?? '';
if (!is_dir($MODULE))  { fwrite(STDERR, "module dir not found: $MODULE\n");  exit(2); }
if (!is_file($FACTORY)) { fwrite(STDERR, "factory not found: $FACTORY\n");   exit(2); }

if (!defined('BASEPATH')) { define('BASEPATH', true); }
require_once $FACTORY;
$declared = array();      // ext name => sentinel fn
foreach (Crypto_processor_factory::required_extensions() as $e) {
    $declared[$e['ext']] = $e['fn'];
}

$fail = 0; $ok = 0;
function pass($m, $d = '') { global $ok;   printf("  ok    %-46s %s\n", $m, $d); $ok++; }
function bad($m, $d = '')  { global $fail; printf("  FAIL  %-46s %s\n", $m, $d); $fail++; }

// ---------------------------------------------------------------------------
// Map a called function name to the NON-core extension it comes from. Anything
// not matched here is treated as always-available (Core/standard/pcre/date/
// hash/json/spl/Reflection/filter) -- those are compiled in and need no
// declaration. Only the risky, separately-packaged extensions are listed.
// ---------------------------------------------------------------------------
function ext_of($fn)
{
    $fn = strtolower($fn);
    $map = array(
        'bcmath'   => '/^bc(add|sub|mul|div|mod|pow|powmod|comp|scale|sqrt)$/',
        'curl'     => '/^curl_/',
        'gettext'  => '/^(gettext|dgettext|dcgettext|ngettext|dngettext|bindtextdomain|bind_textdomain_codeset|textdomain)$/',
        'mbstring' => '/^mb_/',
        'gmp'      => '/^gmp_/',
        'ctype'    => '/^ctype_/',
        'iconv'    => '/^iconv($|_)/',
        'intl'     => '/^(numfmt_|collator_|datefmt_|normalizer_|transliterator_|locale_|grapheme_|intltz_|intlcal_|msgfmt_|resourcebundle_)/',
        'gd'       => '/^(imagecreate|imagepng|imagejpeg|imagegif|imagecolorallocate|imagettftext|imagedestroy|gd_info)/',
        'exif'     => '/^exif_/',
        'posix'    => '/^posix_/',
        'pcntl'    => '/^pcntl_/',
        'sockets'  => '/^socket_/',
        'ldap'     => '/^ldap_/',
        'ftp'      => '/^ftp_/',
        'apcu'     => '/^apcu_/',
        'redis'    => '/^redis_/',
    );
    if ($fn === '_') { return 'gettext'; }
    foreach ($map as $ext => $re) {
        if (preg_match($re, $fn)) { return $ext; }
    }
    return null;   // core / always-available
}

// Collect (function-name => [files]) for every function CALL in a file.
function calls_in($file)
{
    $src = file_get_contents($file);
    $t = token_get_all($src);
    $n = count($t);
    $out = array();
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i]) || $t[$i][0] !== T_STRING) { continue; }
        // previous meaningful token must NOT make this a method/static call or a declaration
        $p = $i - 1;
        while ($p >= 0 && is_array($t[$p]) && in_array($t[$p][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) { $p--; }
        if ($p >= 0 && is_array($t[$p]) && in_array($t[$p][0], array(T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_OBJECT_OPERATOR), true)) { continue; }
        // next meaningful token must be '('
        $q = $i + 1;
        while ($q < $n && is_array($t[$q]) && in_array($t[$q][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) { $q++; }
        if ($q < $n && $t[$q] === '(') {
            $out[strtolower($t[$i][1])] = true;
        }
    }
    return array_keys($out);
}

// ---------------------------------------------------------------------------
echo "==============================================================\n";
echo " slice 12 (part A) | PHP extension dependency audit\n";
echo " module=$MODULE\n";
echo "==============================================================\n";

$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($MODULE, FilesystemIterator::SKIP_DOTS));
$files = array();
foreach ($rii as $f) {
    if ($f->isFile() && strtolower($f->getExtension()) === 'php') { $files[] = $f->getPathname(); }
}
sort($files);

$found = array();   // ext => [ 'fns'=>set, 'files'=>set ]
foreach ($files as $file) {
    $names = calls_in($file);
    $src   = file_get_contents($file);
    foreach ($names as $fn) {
        $ext = ext_of($fn);
        if ($ext === null) { continue; }
        if (!isset($found[$ext])) { $found[$ext] = array('fns' => array(), 'files' => array()); }
        $found[$ext]['fns'][$fn] = true;
        $found[$ext]['files'][basename($file)] = true;
    }
}

ksort($found);
echo "\n  extensions the add-on calls into:\n";
foreach ($found as $ext => $info) {
    $fns = implode(',', array_keys($info['fns']));
    if (isset($declared[$ext])) {
        pass("declared+checked: $ext", "($fns)");
    } elseif ($ext === 'gettext') {
        pass("ASTPP baseline: gettext", "($fns)");
    } elseif ($ext === 'mbstring') {
        // Allowed only if EVERY file using mb_* also carries a function_exists guard.
        $unguarded = array();
        foreach (array_keys($info['files']) as $bn) {
            foreach ($files as $file) {
                if (basename($file) !== $bn) { continue; }
                $src = file_get_contents($file);
                if (strpos($src, "function_exists('mb_") === false
                    && strpos($src, 'function_exists("mb_') === false) {
                    $unguarded[$bn] = true;
                }
            }
        }
        if (empty($unguarded)) {
            pass("optional (guarded): mbstring", "($fns)");
        } else {
            bad("mbstring used WITHOUT function_exists guard", implode(',', array_keys($unguarded)));
        }
    } else {
        bad("UNDECLARED extension dependency: $ext",
            "($fns) -- declare+check it in required_extensions() or use a core equivalent");
    }
}

// ---------------------------------------------------------------------------
// Paired positives: the audit must actually SEE the real dependency, and the
// declared sentinels must be loadable -- otherwise "no undeclared deps" could
// pass vacuously on a scan that found nothing.
// ---------------------------------------------------------------------------
echo "\n  -- the mechanism that would have caught the bcmath bug --\n";
if (isset($found['bcmath'])) { pass('bcmath IS detected as a real dependency'); }
else { bad('bcmath NOT detected', 'the audit is not seeing bc* calls -- scan is broken'); }
if (isset($declared['bcmath'])) { pass('bcmath IS declared in required_extensions()'); }
else { bad('bcmath NOT declared', 'the health panel would not check it'); }

foreach ($declared as $ext => $fn) {
    if (function_exists($fn)) { pass("sentinel present in this PHP: $ext ($fn)"); }
    else { bad("sentinel MISSING in this PHP: $ext ($fn)", 'the test image itself lacks a required extension'); }
}

if (getenv('CRYPTO_GATEWAY_CANARY') === '1') {
    bad('CANARY', 'canary armed -- this failure is expected and required');
}

echo "\n";
printf("audit: %d ok, %d FAIL\n", $ok, $fail);
exit($fail === 0 ? 0 : 1);
