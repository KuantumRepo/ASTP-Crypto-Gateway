<?php
/**
 * Crypto Gateway -- route resolution probe (slice 10, part 1).
 *
 * Every menu_modules and cron_settings row this add-on installs points at a
 * URL. Nothing until now checked that those URLs actually reach code: the
 * clean-room install proved the SQL runs, and the slice suite exercised the
 * controller classes directly, but the PATH the panel and cron hand to the
 * router was never resolved. A menu row aimed at a controller file whose name
 * differs from the URL only in case (the ext4 bug that clean-room caught once
 * already) installs cleanly, shows up in the menu, and 404s when clicked.
 *
 * This resolves each installed URL the way MX_Router::locate() does
 * (application/third_party/MX/Router.php:70-138) and asserts two things the
 * router itself asserts at request time:
 *
 *   1. the controller FILE exists at the exact case the URL segment uses --
 *      is_file() here is case-sensitive because this runs on the Linux test
 *      image, so a case mismatch fails exactly as it would on the server;
 *   2. the resolved METHOD exists as a routable (public, non-underscore)
 *      method on that controller class.
 *
 * It reads the install SQL, so adding a menu/cron row without a matching
 * controller+method fails this probe -- the row does not have to be kept in
 * sync with a hand-written list here.
 *
 * Usage:  php route_resolve_probe.php <install.sql> <modules-dir>
 * Exit:   0 all routes resolve, 1 otherwise.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$sql_path    = $argv[1] ?? '';
$modules_dir = $argv[2] ?? '';

if (!is_file($sql_path)) {
    fwrite(STDERR, "install SQL not found: $sql_path\n");
    exit(2);
}
if (!is_dir($modules_dir)) {
    fwrite(STDERR, "modules dir not found: $modules_dir\n");
    exit(2);
}

$MODULE = 'crypto_gateway';
$EXT    = '.php';

$fail = 0;
$ok   = 0;
function pass($name, $detail = '') { global $ok;   printf("  ok    %-46s %s\n", $name, $detail); $ok++; }
function bad($name, $detail = '')  { global $fail; printf("  FAIL  %-46s %s\n", $name, $detail); $fail++; }

// ---------------------------------------------------------------------------
// Extract the installed URLs from the SQL, so the probe is driven by what the
// installer actually writes, not by a list maintained alongside it.
//
// menu_modules rows carry the URL as the module_url string; cron_settings rows
// carry it inside the wget command as {BASE_URL}<path>. Both are matched as a
// crypto_gateway/... path token. Only lines that insert those two tables are
// scanned, so unrelated occurrences (comments, other tables) are ignored.
// ---------------------------------------------------------------------------

$lines = file($sql_path, FILE_IGNORE_NEW_LINES);
$routes = array();   // url => list of source labels

foreach ($lines as $line) {
    $is_menu = (bool) preg_match('/INSERT\s+INTO\s+`?menu_modules`?/i', $line);
    $is_cron = (bool) preg_match('/INSERT\s+INTO\s+`?cron_settings`?/i', $line);
    if (!$is_menu && !$is_cron) {
        continue;
    }
    if (preg_match_all('#crypto_gateway/[A-Za-z0-9_/]+#', $line, $m)) {
        foreach ($m[0] as $url) {
            $label = $is_menu ? 'menu_modules' : 'cron_settings';
            $routes[$url][$label] = true;
        }
    }
}

if (!$routes) {
    bad('extract routes', 'no menu_modules/cron_settings URLs found in SQL');
}

// ---------------------------------------------------------------------------
// Tokeniser: routable methods of a controller file. CI dispatches a method
// only if it is public (an omitted modifier is public) and its name does not
// begin with an underscore; the constructor is never routable. Names are
// compared case-insensitively because PHP method calls are.
// ---------------------------------------------------------------------------

function routable_methods($file)
{
    $src = file_get_contents($file);
    $tokens = token_get_all($src);
    $methods = array();
    $depth = 0;              // brace depth; class body methods sit at depth 1
    $pending_visibility = 'public';
    $seen_modifier = false;

    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        $t = $tokens[$i];

        if (is_array($t)) {
            switch ($t[0]) {
                case T_PUBLIC:    $pending_visibility = 'public';    $seen_modifier = true; break;
                case T_PROTECTED: $pending_visibility = 'protected'; $seen_modifier = true; break;
                case T_PRIVATE:   $pending_visibility = 'private';   $seen_modifier = true; break;
                case T_FUNCTION:
                    // next meaningful token is the method name
                    $j = $i + 1;
                    while ($j < $n && is_array($tokens[$j])
                        && in_array($tokens[$j][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
                        $j++;
                    }
                    // skip "function &name"
                    if ($j < $n && $tokens[$j] === '&') {
                        $j++;
                        while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { $j++; }
                    }
                    if ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                        $name = $tokens[$j][1];
                        $vis  = $seen_modifier ? $pending_visibility : 'public';
                        if ($vis === 'public'
                            && $name[0] !== '_'
                            && strcasecmp($name, '__construct') !== 0) {
                            $methods[strtolower($name)] = true;
                        }
                    }
                    // reset for the next declaration
                    $pending_visibility = 'public';
                    $seen_modifier = false;
                    break;
            }
            continue;
        }

        // scalar tokens: track visibility reset on statement boundaries
        if ($t === '{') { $depth++; }
        elseif ($t === '}') { $depth--; }
        elseif ($t === ';') { $pending_visibility = 'public'; $seen_modifier = false; }
    }
    return $methods;
}

// ---------------------------------------------------------------------------
// MX_Router::locate() for a single module, mirrored exactly. Returns
// [controller_file, method] or [null, reason].
// ---------------------------------------------------------------------------

function resolve($url, $modules_dir, $module, $ext)
{
    $segs = array_values(array_filter(explode('/', $url), function ($s) { return $s !== ''; }));
    $seg_module = $segs[0] ?? null;
    $seg2       = $segs[1] ?? null;
    $seg3       = $segs[2] ?? null;

    if ($seg_module !== $module) {
        return array(null, "url is not under module '$module'");
    }

    $dir = rtrim($modules_dir, '/') . '/' . $module . '/controllers/';
    if (!is_dir($dir)) {
        return array(null, "module controllers dir missing");
    }

    // 1. sub-controller: <seg2>.php
    if ($seg2 !== null && is_file($dir . $seg2 . $ext)) {
        return array($dir . $seg2 . $ext, $seg3 !== null ? $seg3 : 'index');
    }
    // 2. sub-directory under the module
    if ($seg2 !== null && is_dir($dir . $seg2 . '/')) {
        $sub = $dir . $seg2 . '/';
        if (is_file($sub . $seg2 . $ext)) {
            return array($sub . $seg2 . $ext, $seg3 !== null ? $seg3 : 'index');
        }
        if ($seg3 !== null && is_file($sub . $seg3 . $ext)) {
            return array($sub . $seg3 . $ext, $segs[3] ?? 'index');
        }
        return array(null, "no controller in subdirectory '$seg2'");
    }
    // 3. module default controller: <module>.php, method is seg2
    if (is_file($dir . $module . $ext)) {
        return array($dir . $module . $ext, $seg2 !== null ? $seg2 : 'index');
    }
    return array(null, "no controller file resolves '$url'");
}

// ---------------------------------------------------------------------------
// Resolve every installed route.
// ---------------------------------------------------------------------------

echo "==============================================================\n";
echo " slice 10 (part 1) | installed routes resolve to controller+method\n";
echo " sql=$sql_path\n";
echo "==============================================================\n";

ksort($routes);
foreach ($routes as $url => $labels) {
    $src = implode(',', array_keys($labels));
    list($file, $method) = resolve($url, $modules_dir, $MODULE, $EXT);

    if ($file === null) {
        bad("route $url", "[$src] $method");
        continue;
    }

    $base = basename($file);
    pass("controller $url", "-> " . $base . " (from $src)");

    $methods = routable_methods($file);
    if (isset($methods[strtolower($method)])) {
        pass("method   $url", "-> {$base}::{$method}()");
    } else {
        bad("method   $url",
            "{$base} has no routable method '{$method}' (routable: "
            . implode(', ', array_keys($methods)) . ")");
    }
}

// ---------------------------------------------------------------------------
// Paired negatives: the resolver has to be able to say NO, or every "ok" above
// is worthless. A URL at the wrong case, and a real controller with a
// nonexistent method, must both fail to resolve.
// ---------------------------------------------------------------------------

echo "\n  -- discrimination (these MUST fail to resolve) --\n";

list($f_wrongcase, ) = resolve('Crypto_Gateway/pending', $modules_dir, 'Crypto_Gateway', $EXT);
if ($f_wrongcase === null) {
    pass('rejects wrong-case module', 'Crypto_Gateway/pending unresolved');
} else {
    bad('rejects wrong-case module', 'resolved a mis-cased module URL: ' . $f_wrongcase);
}

list($f_real, $m_bogus) = resolve('crypto_gateway/pending_definitely_not_a_method', $modules_dir, $MODULE, $EXT);
if ($f_real !== null) {
    $rm = routable_methods($f_real);
    if (!isset($rm[strtolower($m_bogus)])) {
        pass('rejects nonexistent method', "$m_bogus absent from " . basename($f_real));
    } else {
        bad('rejects nonexistent method', "phantom method resolved: $m_bogus");
    }
} else {
    bad('rejects nonexistent method', 'default controller did not resolve at all');
}

// ---------------------------------------------------------------------------
// Canary: when armed, this probe MUST report failure, proving a green run is
// capable of being red.
// ---------------------------------------------------------------------------
if (getenv('CRYPTO_GATEWAY_CANARY') === '1') {
    bad('CANARY', 'canary armed -- this failure is expected and required');
}

echo "\n";
printf("routes: %d ok, %d FAIL\n", $ok, $fail);
exit($fail === 0 ? 0 : 1);
