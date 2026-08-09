<?php
/**
 * Crypto Gateway -- slice 4 quote math, including under a German locale.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */

define('BASEPATH', __DIR__);

require_once __DIR__
    . '/../web_interface/astpp/application/modules/crypto_gateway/libraries/Crypto_quote.php';

$FAILURES = 0;

function check($label, $got, $want)
{
    global $FAILURES;
    $got  = is_bool($got)  ? ($got  ? 'true' : 'false') : (string) $got;
    $want = is_bool($want) ? ($want ? 'true' : 'false') : (string) $want;

    if ($got === $want) {
        printf("  ok    %-52s %s\n", $label, $got);
    } else {
        printf("  FAIL  %-52s got=%s want=%s\n", $label, $got, $want);
        $FAILURES++;
    }
}

echo "==============================================================\n";
echo " slice 4 | quote math\n";
echo "==============================================================\n";

// ---------------------------------------------------------------------------
echo "\nA. the markup and the offset\n";

// Offset pinned so the arithmetic is checkable; randomness is exercised in B.
$fixed = function ($lo, $hi) { return 37; };
$q = new Crypto_quote(array('markup_percent' => '2.5', 'min_topup' => '5', 'offset_source' => $fixed));
$r = $q->quote('100.00', 'stub', 'EUR');

check('requested unchanged',   $r['requested_amount'], '100.00000');
check('markup is 2.5%',        $r['markup_amount'],    '2.50000');
check('offset is the 37 cents', $r['offset_amount'],   '0.37000');
check('quoted = requested + markup + offset', $r['quoted_amount'], '102.87000');

// The customer's balance rises by what they asked for; the markup and offset
// are ours. Asserted as arithmetic, not restated.
check('balance credit is the requested amount, not the quote',
    $r['requested_amount'], '100.00000');
check('quote exceeds credit by markup + offset',
    bcsub($r['quoted_amount'], $r['requested_amount'], 5),
    bcadd($r['markup_amount'], $r['offset_amount'], 5));

$zero = new Crypto_quote(array('markup_percent' => '0', 'min_topup' => '5', 'offset_source' => $fixed));
$rz = $zero->quote('25', 'stub', 'EUR');
check('zero markup still offsets', $rz['quoted_amount'], '25.37000');

// ---------------------------------------------------------------------------
echo "\nB. two identical requests must not produce identical quotes\n";

// The real defence is the UNIQUE constraint on collision_key, exercised against
// the database in run_slice4.sh. Here: the offset varies, and the collision key
// tracks the amount rather than the request.
$live = new Crypto_quote(array('markup_percent' => '0', 'min_topup' => '5'));

$seen   = array();
$keys   = array();
$rounds = 200;
for ($i = 0; $i < $rounds; $i++) {
    $x = $live->quote('500.00', 'stub', 'EUR');
    $seen[$x['quoted_amount']] = true;
    $keys[$x['collision_key']] = true;
}

// A fixed offset would give exactly 1 distinct value; asserting ">1" would pass
// on a nearly-broken generator, so require most of the range to appear.
check('identical requests span many quoted amounts', count($seen) > 50 ? 'yes' : 'no', 'yes');
check('never exceeds the 99 possible offsets', count($seen) <= 99 ? 'yes' : 'no', 'yes');
check('collision keys track the amount 1:1', count($keys), (string) count($seen));

// The offset must be within the stated range -- a 0 offset would collide with a
// no-offset invoice, and >99 cents would surprise the customer.
$min_seen = null; $max_seen = null;
for ($i = 0; $i < 300; $i++) {
    $c = $live->quote('10.00', 'stub', 'EUR')['offset_amount'];
    if ($min_seen === null || bccomp($c, $min_seen, 5) < 0) { $min_seen = $c; }
    if ($max_seen === null || bccomp($c, $max_seen, 5) > 0) { $max_seen = $c; }
}
check('offset never below 0.01', bccomp($min_seen, '0.01000', 5) >= 0, true);
check('offset never above 0.99', bccomp($max_seen, '0.99000', 5) <= 0, true);

// Same amount, different processor, must not share a collision key: two
// processors cannot confuse each other's invoices.
$a = $live->collision_key('paymento', 'EUR', '500.37000');
$b = $live->collision_key('nowpayments', 'EUR', '500.37000');
$c = $live->collision_key('paymento', 'USD', '500.37000');
check('collision key is per processor', $a === $b ? 'shared' : 'distinct', 'distinct');
check('collision key is per currency',  $a === $c ? 'shared' : 'distinct', 'distinct');
check('collision key is stable for the same inputs',
    $a, $live->collision_key('paymento', 'EUR', '500.37000'));

// ---------------------------------------------------------------------------
echo "\nC. rejected inputs\n";

$bad = array(
    '12,50'      => 'a decimal comma -- what a German keyboard produces',
    '1 000'      => 'a thousands separator',
    '1,000.00'   => 'a grouped amount',
    '-5.00'      => 'negative',
    '+5.00'      => 'signed',
    '1e3'        => 'exponent notation',
    ''           => 'empty',
    'abc'        => 'not a number',
    '5.123456'   => 'more precision than the column holds',
    '0x10'       => 'hex',
    '00025'      => 'leading zeroes',
    '.5'         => 'no integer part',
    '5.'         => 'trailing point',
);
foreach ($bad as $input => $why) {
    $refused = false;
    try {
        $live->quote($input, 'stub', 'EUR');
    } catch (Crypto_quote_error $e) {
        $refused = true;
    }
    check('refused ' . var_export($input, true) . ' (' . $why . ')', $refused, true);
}

// Surrounding whitespace is trimmed rather than refused: it cannot change what
// the number means, and browsers and autofill produce it constantly. Asserted
// with the resulting VALUE, not merely "it was accepted" -- trimming to the
// wrong number would otherwise look like success.
foreach (array(' 25.00', '25.00 ', "\t25.00\n", '  25.00  ') as $padded) {
    $got = '';
    try {
        $got = $live->quote($padded, 'stub', 'EUR')['requested_amount'];
    } catch (Crypto_quote_error $e) {
        $got = 'REFUSED:' . $e->getMessage();
    }
    check('whitespace trimmed, value intact: ' . var_export($padded, true), $got, '25.00000');
}

// But whitespace INSIDE the number is a thousands separator, not padding.
$inner = false;
try { $live->quote('2 5.00', 'stub', 'EUR'); } catch (Crypto_quote_error $e) { $inner = true; }
check('internal whitespace still refused', $inner, true);

// ...and the floor and ceiling.
$bounded = new Crypto_quote(array('markup_percent' => '0', 'min_topup' => '10', 'max_topup' => '1000'));
foreach (array('9.99' => 'amount_below_minimum', '1000.01' => 'amount_above_maximum') as $amt => $want) {
    $msg = '';
    try { $bounded->quote($amt, 'stub', 'EUR'); } catch (Crypto_quote_error $e) { $msg = $e->getMessage(); }
    check('refused ' . $amt, $msg, $want);
}
$edge = $bounded->quote('10', 'stub', 'EUR');
check('exactly the minimum is accepted', $edge['requested_amount'], '10.00000');

// A setting that has picked up a comma must not silently change the markup.
// bcmath parses "2,5" as 2, so accepting it would quietly halve the fee.
$commafied = new Crypto_quote(array('markup_percent' => '2,5', 'min_topup' => '5', 'offset_source' => $fixed));
check('markup setting with a comma falls back to 0',
    $commafied->quote('100', 'stub', 'EUR')['markup_amount'], '0.00000');

// ---------------------------------------------------------------------------
echo "\nD. the same money in German\n";

// PROVE THE HAZARD IS LIVE FIRST. Without this, every assertion below would
// pass on a machine where de_DE is missing: setlocale() would return FALSE, the
// process would stay in "C", and "identical under de_DE" would be a statement
// about nothing. This is the failure mode the audit found elsewhere.
$applied = setlocale(LC_ALL, 'de_DE.UTF-8');
check('de_DE.UTF-8 actually applied', $applied === false ? 'MISSING' : 'applied', 'applied');

$float_cast = (string) 12.5;
check('a raw float cast really does emit a comma here',
    strpos($float_cast, ',') !== false ? 'comma' : 'point', 'comma');
check('  (the exact string PHP produces)', $float_cast, '12,5');

// Now the actual claim: the money path is indifferent to it.
$de = new Crypto_quote(array('markup_percent' => '2.5', 'min_topup' => '5', 'offset_source' => $fixed));
$rde = $de->quote('100.00', 'stub', 'EUR');

check('requested identical under de_DE', $rde['requested_amount'], $r['requested_amount']);
check('markup identical under de_DE',    $rde['markup_amount'],    $r['markup_amount']);
check('offset identical under de_DE',    $rde['offset_amount'],    $r['offset_amount']);
check('quoted identical under de_DE',    $rde['quoted_amount'],    $r['quoted_amount']);
check('collision key identical under de_DE', $rde['collision_key'], $r['collision_key']);

// No comma anywhere in the values that reach SQL. MySQL would read "102,87" as
// 102 and silently undercharge.
$has_comma = 0;
foreach ($rde as $k => $v) {
    if (is_string($v) && strpos($v, ',') !== false) {
        $has_comma++;
        printf("        comma found in %s = %s\n", $k, $v);
    }
}
check('no comma in any quoted value', $has_comma, '0');

// A German customer typing their own decimal comma is refused, not coerced.
$refused = false;
try { $de->quote('12,50', 'stub', 'EUR'); } catch (Crypto_quote_error $e) { $refused = true; }
check('customer typing 12,50 under de_DE is refused', $refused, true);

setlocale(LC_ALL, 'C');
check('locale restored for later tests', (string) 12.5, '12.5');

// ---------------------------------------------------------------------------
echo "\n";
// Canary. A deliberately impossible assertion, off unless asked for.
//
// It answers the one question a suite cannot answer about itself: is a reported
// PASS worth anything? Run with CRYPTO_GATEWAY_CANARY=1 and every section must
// report failure. If any still says PASS, the harness is lying -- which has
// happened twice here: four responses identical for the wrong reason, and a
// pipeline that threw away a probe's exit status.
if (getenv('CRYPTO_GATEWAY_CANARY') === '1') {
    echo "\n  CANARY ACTIVE -- this probe MUST report failure\n";
    check('canary (never passes)', 'harness-would-be-lying', 'this-can-never-match');
}

if ($FAILURES === 0) {
    echo "PASS (slice 4 quote math)\n";
    exit(0);
}
echo "FAIL (slice 4 quote math): $FAILURES assertion(s)\n";
exit(1);
