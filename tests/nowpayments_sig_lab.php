<?php
/**
 * Crypto Gateway -- NOWPayments signature lab.
 *
 * Answers ONE question, on the box that holds the evidence: which
 * canonicalisation of a captured webhook body reproduces the signature
 * NOWPayments actually sent?
 *
 * Written for the live incident of 2026-08: five real IPNs, header found,
 * every candidate rejected, money in the wallet, nothing credited
 * (crypto_webhook_event id 9 is the fixture). The adapter fix rides on the
 * claim that NOWPayments' Node stack signs JSON.stringify(deepSort(payload))
 * and that PHP re-encoding breaks on tiny floats (0.00009756 -> 9.756e-5).
 * This script is the proof gate for that claim: the release does not ship
 * until it reports a match on the real event.
 *
 * Usage, on the server, from any directory:
 *
 *   php nowpayments_sig_lab.php --event=9
 *   php nowpayments_sig_lab.php --event=9 --config=/var/lib/astpp/astpp-config.conf
 *   php nowpayments_sig_lab.php --event=9 --db-host=... --db-user=... --db-pass=... --db-name=...
 *
 * Reads: crypto_webhook_event (raw_body, signature_value, body_sha256,
 * body_truncated) and the IPN secret from `system`.`crypto_webhook_secret`.
 *
 * THE SECRET IS NEVER PRINTED. Nothing this prints is confidential: the
 * signature is already in your database, the candidate HMACs are the same
 * kind of value, and the body export is payment metadata you already hold.
 * The base64 body export at the end is meant to leave the server -- it
 * becomes the permanent test fixture.
 *
 * Requires: PHP CLI with mysqli. No framework, no other files.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */

if (PHP_SAPI !== 'cli') {
    exit("cli only\n");
}

// ---------------------------------------------------------------------------
// Arguments
// ---------------------------------------------------------------------------

$opt = getopt('', array(
    'event:', 'config::', 'db-host::', 'db-user::', 'db-pass::', 'db-name::',
    'secret-setting::',
));

if (!isset($opt['event']) || !preg_match('/^\d+$/', (string) $opt['event'])) {
    fwrite(STDERR, "usage: php nowpayments_sig_lab.php --event=<crypto_webhook_event id> [--config=/var/lib/astpp/astpp-config.conf]\n");
    exit(2);
}
$event_id       = (int) $opt['event'];
$secret_setting = isset($opt['secret-setting']) ? (string) $opt['secret-setting'] : 'crypto_webhook_secret';

if (isset($opt['db-host']) || isset($opt['db-user']) || isset($opt['db-pass']) || isset($opt['db-name'])) {
    $db = array(
        'host' => isset($opt['db-host']) ? $opt['db-host'] : 'localhost',
        'user' => isset($opt['db-user']) ? $opt['db-user'] : '',
        'pass' => isset($opt['db-pass']) ? $opt['db-pass'] : '',
        'name' => isset($opt['db-name']) ? $opt['db-name'] : 'astpp',
    );
} else {
    $conf_path = isset($opt['config']) ? (string) $opt['config'] : '/var/lib/astpp/astpp-config.conf';
    if (!is_readable($conf_path)) {
        fwrite(STDERR, "cannot read $conf_path -- pass --config= or explicit --db-* flags\n");
        exit(2);
    }
    $ini = parse_ini_file($conf_path);
    if (!is_array($ini) || !isset($ini['dbhost'])) {
        fwrite(STDERR, "$conf_path did not parse as the ASTPP config (no dbhost)\n");
        exit(2);
    }
    $db = array(
        'host' => (string) $ini['dbhost'],
        'user' => (string) $ini['dbuser'],
        'pass' => (string) $ini['dbpass'],
        'name' => (string) $ini['dbname'],
    );
}

// ---------------------------------------------------------------------------
// Fetch the evidence
// ---------------------------------------------------------------------------

mysqli_report(MYSQLI_REPORT_OFF);
$link = @mysqli_connect($db['host'], $db['user'], $db['pass'], $db['name']);
if (!$link) {
    fwrite(STDERR, 'db connect failed: ' . mysqli_connect_error() . "\n");
    exit(2);
}

$stmt = mysqli_prepare($link,
    'SELECT processor, raw_body, body_bytes, body_truncated, body_sha256,'
    . ' signature_header_name, signature_value, received_at, outcome'
    . ' FROM crypto_webhook_event WHERE id = ?');
mysqli_stmt_bind_param($stmt, 'i', $event_id);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$ev  = $res ? mysqli_fetch_assoc($res) : null;
if (!$ev) {
    fwrite(STDERR, "no crypto_webhook_event row with id $event_id\n");
    exit(2);
}

$stmt = mysqli_prepare($link, 'SELECT value FROM `system` WHERE name = ?');
mysqli_stmt_bind_param($stmt, 's', $secret_setting);
mysqli_stmt_execute($stmt);
$res    = mysqli_stmt_get_result($stmt);
$row    = $res ? mysqli_fetch_row($res) : null;
$secret = $row !== null ? (string) $row[0] : '';

// The API key too -- ONLY as a credential-swap test key (a pasted-into-the-
// wrong-field mistake makes every signature fail exactly like a format bug).
$api_key = '';
$stmt = mysqli_prepare($link, "SELECT value FROM `system` WHERE name = 'crypto_nowpayments_api_key'");
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$row = $res ? mysqli_fetch_row($res) : null;
$api_key = $row !== null ? (string) $row[0] : '';
mysqli_close($link);

$raw   = (string) $ev['raw_body'];
$given = strtolower(trim((string) $ev['signature_value']));

echo "event $event_id  processor={$ev['processor']}  received_at={$ev['received_at']}  outcome={$ev['outcome']}\n";
echo 'signature header: ' . $ev['signature_header_name'] . "\n";
echo 'signature value:  ' . $given . "\n";
echo 'body bytes:       ' . strlen($raw) . " (recorded body_bytes={$ev['body_bytes']})\n";
echo 'body sha256:      ' . hash('sha256', $raw)
    . (hash('sha256', $raw) === $ev['body_sha256'] ? '  == stored, intact' : "  != stored {$ev['body_sha256']}  <-- BODY DOES NOT MATCH CAPTURE") . "\n";

// Secret diagnostics WITHOUT printing the secret. The fingerprint lets you
// compare against a fresh copy from the NOWPayments dashboard, locally:
//   printf '%s' 'PASTE-DASHBOARD-SECRET-HERE' | php -r 'echo substr(hash("sha256", stream_get_contents(STDIN)), 0, 12), "\n";'
// Same 12 hex digits = same secret. Different = the stored secret is stale.
$ws = ($secret !== trim($secret)) || preg_match('/[\r\n\t ]/', $secret);
echo "secret:           loaded from `$secret_setting` (" . strlen($secret) . ' chars, fingerprint '
    . substr(hash('sha256', $secret), 0, 12)
    . ($ws ? ', CONTAINS WHITESPACE -- trimmed variant tested below' : '') . ")\n\n";

if ((int) $ev['body_truncated'] === 1) {
    fwrite(STDERR, "body_truncated=1: the stored body is INCOMPLETE (>64KiB). No candidate can be trusted from it. Stopping.\n");
    exit(2);
}
if ($secret === '') {
    fwrite(STDERR, "IPN secret `$secret_setting` is empty -- nothing to sign with. Stopping.\n");
    exit(2);
}
if ($given === '') {
    fwrite(STDERR, "event has no captured signature_value -- nothing to compare against. Stopping.\n");
    exit(2);
}

// ---------------------------------------------------------------------------
// Candidate canonicalisations.
//
// lexeme-*: reorder the RAW BYTES, values never re-encoded (the fix).
// php-*:    json_decode + sort + json_encode (the old adapter and
//           NOWPayments' own PHP sample -- expected to fail on tiny floats).
// ---------------------------------------------------------------------------

function lab_ws($s, &$i) {
    $n = strlen($s);
    while ($i < $n && ($s[$i] === ' ' || $s[$i] === "\t" || $s[$i] === "\n" || $s[$i] === "\r")) { $i++; }
}
function lab_string($s, &$i) {
    $start = $i; $n = strlen($s); $i++;
    while ($i < $n) {
        if ($s[$i] === '\\') { $i += 2; continue; }
        if ($s[$i] === '"') { $i++; return substr($s, $start, $i - $start); }
        $i++;
    }
    return null;
}
function lab_value($s, &$i) {
    lab_ws($s, $i);
    if ($i >= strlen($s)) { return null; }
    $c = $s[$i];
    if ($c === '{') {
        $i++; $members = array(); $seen = array();
        lab_ws($s, $i);
        if ($i < strlen($s) && $s[$i] === '}') { $i++; return array('t' => 'obj', 'm' => $members); }
        while (true) {
            lab_ws($s, $i);
            if ($i >= strlen($s) || $s[$i] !== '"') { return null; }
            $rk = lab_string($s, $i);
            if ($rk === null) { return null; }
            $dk = json_decode($rk, true);
            if (!is_string($dk)) { return null; }
            lab_ws($s, $i);
            if ($i >= strlen($s) || $s[$i] !== ':') { return null; }
            $i++;
            $child = lab_value($s, $i);
            if ($child === null) { return null; }
            if (isset($seen[$dk])) { $members[$seen[$dk]] = array($dk, $rk, $child); }
            else { $seen[$dk] = count($members); $members[] = array($dk, $rk, $child); }
            lab_ws($s, $i);
            if ($i >= strlen($s)) { return null; }
            if ($s[$i] === ',') { $i++; continue; }
            if ($s[$i] === '}') { $i++; return array('t' => 'obj', 'm' => $members); }
            return null;
        }
    }
    if ($c === '[') {
        $i++; $items = array();
        lab_ws($s, $i);
        if ($i < strlen($s) && $s[$i] === ']') { $i++; return array('t' => 'arr', 'm' => $items); }
        while (true) {
            $child = lab_value($s, $i);
            if ($child === null) { return null; }
            $items[] = $child;
            lab_ws($s, $i);
            if ($i >= strlen($s)) { return null; }
            if ($s[$i] === ',') { $i++; continue; }
            if ($s[$i] === ']') { $i++; return array('t' => 'arr', 'm' => $items); }
            return null;
        }
    }
    if ($c === '"') {
        $r = lab_string($s, $i);
        return $r === null ? null : array('t' => 'lex', 'r' => $r);
    }
    if ($c === '-' || ($c >= '0' && $c <= '9')) {
        if (!preg_match('/-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/A', $s, $m, 0, $i)) { return null; }
        $i += strlen($m[0]);
        return array('t' => 'lex', 'r' => $m[0]);
    }
    foreach (array('true', 'false', 'null') as $lit) {
        if (substr($s, $i, strlen($lit)) === $lit) { $i += strlen($lit); return array('t' => 'lex', 'r' => $lit); }
    }
    return null;
}
function lab_emit($node, $deep, $depth) {
    if ($node['t'] === 'lex') { return $node['r']; }
    if ($node['t'] === 'arr') {
        $parts = array();
        foreach ($node['m'] as $it) { $parts[] = lab_emit($it, $deep, $depth + 1); }
        return '[' . implode(',', $parts) . ']';
    }
    $members = $node['m'];
    if ($depth === 0 || $deep) {
        usort($members, function ($a, $b) { return strcmp($a[0], $b[0]); });
    }
    $parts = array();
    foreach ($members as $m) { $parts[] = $m[1] . ':' . lab_emit($m[2], $deep, $depth + 1); }
    return '{' . implode(',', $parts) . '}';
}
function lab_lexeme_canon($raw, $deep) {
    $i = 0;
    $node = lab_value($raw, $i);
    if ($node === null) { return null; }
    lab_ws($raw, $i);
    return $i === strlen($raw) ? lab_emit($node, $deep, 0) : null;
}
function lab_tksort(&$a) {
    ksort($a);
    foreach (array_keys($a) as $k) { if (is_array($a[$k])) { lab_tksort($a[$k]); } }
}
function lab_php_canon($raw, $deep) {
    $a = json_decode($raw, true);
    if (!is_array($a)) { return null; }
    if ($deep) { lab_tksort($a); } else { ksort($a); }
    return json_encode($a, JSON_UNESCAPED_SLASHES);
}

// --- v2 forms, added after the first live run matched NOTHING -------------
//
// That run also showed the body is ALREADY deep-sorted (lexeme canonical
// sha256 == raw sha256), so if the secret is right, they sign different
// CONTENT than they deliver. Two documented-or-plausible shapes:

// (a) Their docs' verification step, taken LITERALLY:
//         JSON.stringify(params, Object.keys(params).sort())
//     An ARRAY replacer in JSON.stringify is a property whitelist applied at
//     EVERY depth: nested objects keep only keys that also appear at the top
//     level, in replacer order. For this payload that serialises fee as {}.
function lab_top_keys($node) {
    $keys = array();
    if ($node['t'] === 'obj') {
        foreach ($node['m'] as $m) { $keys[] = $m[0]; }
    }
    sort($keys, SORT_STRING);
    return $keys;
}
function lab_emit_replacer($node, $list) {
    if ($node['t'] === 'lex') { return $node['r']; }
    if ($node['t'] === 'arr') {
        $parts = array();
        foreach ($node['m'] as $it) { $parts[] = lab_emit_replacer($it, $list); }
        return '[' . implode(',', $parts) . ']';
    }
    $by_key = array();
    foreach ($node['m'] as $m) { $by_key[$m[0]] = $m; }
    $parts = array();
    foreach ($list as $k) {
        if (isset($by_key[$k])) {
            $m = $by_key[$k];
            $parts[] = $m[1] . ':' . lab_emit_replacer($m[2], $list);
        }
    }
    return '{' . implode(',', $parts) . '}';
}
function lab_replacer_canon($raw) {
    $i = 0;
    $node = lab_value($raw, $i);
    if ($node === null) { return null; }
    lab_ws($raw, $i);
    if ($i !== strlen($raw)) { return null; }
    return lab_emit_replacer($node, lab_top_keys($node));
}

// (b) An "All-Strings" rendering signed server-side while the "Classic"
//     numeric rendering is delivered: same tree, every number quoted
//     (exact lexeme, so no precision games), null stays null.
function lab_quote_numbers($node) {
    if ($node['t'] === 'lex') {
        $c = $node['r'][0];
        if ($c === '-' || ($c >= '0' && $c <= '9')) {
            $node['r'] = '"' . $node['r'] . '"';
        }
        return $node;
    }
    foreach ($node['m'] as $k => $child) {
        if ($node['t'] === 'obj') {
            $node['m'][$k][2] = lab_quote_numbers($child[2]);
        } else {
            $node['m'][$k] = lab_quote_numbers($child);
        }
    }
    return $node;
}
function lab_all_strings_canon($raw, $replacer) {
    $i = 0;
    $node = lab_value($raw, $i);
    if ($node === null) { return null; }
    lab_ws($raw, $i);
    if ($i !== strlen($raw)) { return null; }
    $node = lab_quote_numbers($node);
    return $replacer
        ? lab_emit_replacer($node, lab_top_keys($node))
        : lab_emit($node, true, 0);
}

$forms = array(
    'raw-body'             => $raw,
    'lexeme-deep'          => lab_lexeme_canon($raw, true),
    'lexeme-shallow'       => lab_lexeme_canon($raw, false),
    'php-deep'             => lab_php_canon($raw, true),
    'php-shallow'          => lab_php_canon($raw, false),
    'replacer-filtered'    => lab_replacer_canon($raw),
    'all-strings-deep'     => lab_all_strings_canon($raw, false),
    'all-strings-replacer' => lab_all_strings_canon($raw, true),
);

// Secrets: as stored, trimmed (paste artefacts), and the API key (a
// pasted-into-the-wrong-field mistake fails exactly like a format bug).
$secrets = array('stored' => $secret);
if (trim($secret) !== $secret && trim($secret) !== '') {
    $secrets['stored-trimmed'] = trim($secret);
}
if (trim($api_key) !== '' && trim($api_key) !== $secret) {
    $secrets['api-key-swap-test'] = trim($api_key);
}

$matches = array();
echo str_pad('form', 22) . str_pad('secret', 19) . str_pad('verdict', 9)
    . str_pad('canonical sha256 (first 16)', 29) . "hmac-sha512\n";
foreach ($forms as $fname => $canonical) {
    if ($canonical === null) {
        echo str_pad($fname, 22) . str_pad('-', 19) . str_pad('n/a', 9) . "did not canonicalise\n";
        continue;
    }
    foreach ($secrets as $sname => $key) {
        $mac = strtolower(hash_hmac('sha512', $canonical, $key));
        $hit = hash_equals($mac, $given);
        if ($hit) { $matches[] = "$fname x $sname"; }
        echo str_pad($fname, 22) . str_pad($sname, 19) . str_pad($hit ? 'MATCH' : 'no', 9)
            . str_pad(substr(hash('sha256', $canonical), 0, 16), 29) . $mac . "\n";
    }
}

echo "\n";
if (count($matches) === 0) {
    echo "NO CANDIDATE MATCHES -- and the body is " . (hash('sha256', (string) lab_lexeme_canon($raw, true)) === hash('sha256', $raw)
        ? "already sorted, so no re-ordering can change this verdict.\n"
        : "not sorted.\n");
    echo "With every serialisation shape ruled out, the remaining explanation is\n";
    echo "the SECRET. Re-copy the IPN secret from the NOWPayments dashboard\n";
    echo "(Settings -> Payments -> IPN), compare its fingerprint (see above),\n";
    echo "update it in Admin -> Configuration -> Crypto Gateway, and re-run this\n";
    echo "script. If the fingerprints already agree, contact\n";
    echo "support@nowpayments.io with the payment id -- their own docs name that\n";
    echo "as the escalation for a signature that their published method cannot\n";
    echo "reproduce. Do not ship on theory either way.\n";
} else {
    echo 'MATCH: ' . implode(' | ', $matches) . "\n";
    echo "Pin the matching form's canonical sha256 into tests/nowpayments_probe.php\n";
    echo "(section D3) alongside the body export below, and if the matching secret\n";
    echo "is not 'stored', fix the stored credential accordingly.\n";
}

echo "\n--- raw_body export (base64, for the permanent fixture) ---\n";
echo chunk_split(base64_encode($raw), 76);
echo "--- end export ---\n";

exit(count($matches) > 0 ? 0 : 1);
