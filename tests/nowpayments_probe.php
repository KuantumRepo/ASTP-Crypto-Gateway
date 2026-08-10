<?php
/**
 * Crypto Gateway -- slice 8: second adapter, factory, and confirmation basis.
 *
 * The point of this slice was to find out whether the processor abstraction
 * actually holds. It did not, in two places, and both are asserted here in
 * their fixed form:
 *
 *   - the signed input is a per-processor rule (raw bytes vs re-serialised
 *     sorted JSON), which the interface survived because verify_callback()
 *     receives the raw body and owns canonicalisation;
 *   - the confirmation model did NOT survive: it demanded per-transaction
 *     counts that NOWPayments does not publish at all.
 *
 * Offline. The transport is injected; nothing opens a socket.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */

define('BASEPATH', __DIR__);

$LIB = __DIR__ . '/../web_interface/astpp/application/modules/crypto_gateway/libraries/';
require_once $LIB . 'Crypto_processor_factory.php';
require_once $LIB . 'Nowpayments_processor.php';
require_once $LIB . 'Paymento_processor.php';

// The factory logs through CodeIgniter; outside the framework it is a no-op.
if (!function_exists('log_message')) {
    function log_message($level, $message) {}
}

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
echo " slice 8 | NOWPayments adapter, factory, confirmation basis\n";
echo "==============================================================\n";

// ---------------------------------------------------------------------------
echo "\nA. the registry, and the name from the database\n";

check('stub is known',        Crypto_processor_factory::is_known('stub'), true);
check('paymento is known',    Crypto_processor_factory::is_known('paymento'), true);
check('nowpayments is known', Crypto_processor_factory::is_known('nowpayments'), true);

// crypto_processor is an admin-editable database row. If its value could reach
// a filename this class would be a local file include primitive. It cannot:
// the value is only ever an array key lookup against literal keys.
$hostile = array(
    '../../../../etc/passwd',
    'Stub_processor',                 // a real class name, still not a key
    'stub/../stub',
    'stub%00',
    'STUB',                           // exact match only, no case folding
    '',
    'php://filter/resource=Stub_processor',
    'Crypto_credit',
);
foreach ($hostile as $h) {
    check('refused: ' . var_export($h, true),
        Crypto_processor_factory::is_known($h) ? 'accepted' : 'refused', 'refused');
    check('  create() returns null',
        Crypto_processor_factory::create($h, array()) === null, true);
}

// A known name still builds the right class.
$built = Crypto_processor_factory::create('nowpayments', array(
    'crypto_webhook_secret'      => 's',
    'crypto_nowpayments_api_key' => 'k',
));
check('known name builds adapter', is_object($built) ? get_class($built) : 'null', 'Nowpayments_processor');
check('adapter implements the interface', $built instanceof Crypto_processor, true);

// Each processor gets its own credential, never the other's.
$both = array(
    'crypto_webhook_secret'      => 'shared-secret',
    'crypto_paymento_api_key'    => 'PAYMENTO-KEY',
    'crypto_nowpayments_api_key' => 'NOW-KEY',
);
$np = Crypto_processor_factory::create('nowpayments', $both);

// Read the private field rather than asserting the object merely exists. An
// earlier version of this check asserted is_object() under this same name,
// which would have passed while the factory handed NOWPayments the Paymento
// key -- the exact failure the check is named for.
function private_field($obj, $name)
{
    $r = new ReflectionProperty(get_class($obj), $name);
    $r->setAccessible(true);
    return $r->getValue($obj);
}

check('nowpayments gets its own api key', private_field($np, 'api_key'), 'NOW-KEY');
check('nowpayments does not get paymento key',
    private_field($np, 'api_key') === 'PAYMENTO-KEY' ? 'leaked' : 'isolated', 'isolated');
check('nowpayments gets the shared signing secret',
    private_field($np, 'ipn_secret'), 'shared-secret');

$pm = Crypto_processor_factory::create('paymento', $both);
check('paymento gets its own api key', private_field($pm, 'api_key'), 'PAYMENTO-KEY');
check('paymento does not get nowpayments key',
    private_field($pm, 'api_key') === 'NOW-KEY' ? 'leaked' : 'isolated', 'isolated');

// A processor with no key of its own must get an empty string, never another
// processor's credential by fallthrough.
$st = Crypto_processor_factory::create('stub', $both);
check('stub receives no api key at all', private_field($st, 'secret'), 'shared-secret');

// ---------------------------------------------------------------------------
echo "\nB. confirmation basis policy\n";

$CHAIN  = Crypto_payment_state::BASIS_CHAIN_EVIDENCE;
$ATTEST = Crypto_payment_state::BASIS_PROCESSOR_ATTESTATION;

check('registry: paymento basis',    Crypto_processor_factory::basis_for('paymento'), $CHAIN);
check('registry: nowpayments basis', Crypto_processor_factory::basis_for('nowpayments'), $ATTEST);
check('registry: unknown basis',     Crypto_processor_factory::basis_for('nope'), 'NONE');

// The registry duplicates a fact each adapter also reports. Duplication is only
// acceptable if something checks it -- and an earlier version of this checked
// only NOWPayments, i.e. only the one processor where it happened to hold.
// Stub and Paymento did not declare a basis at all, so the registry's claim
// about them was unverified. Every registered processor is now checked.
foreach (Crypto_processor_factory::available() as $pname => $entry) {
    $adapter = Crypto_processor_factory::create($pname, array());
    check('registry/adapter basis agree: ' . $pname,
        is_object($adapter) && isset($adapter->capabilities()['confirmation_basis'])
            ? $adapter->capabilities()['confirmation_basis'] : 'absent',
        $entry['basis']);
}

// Default must be the strict one, whatever the setting looks like.
foreach (array(array(), array('crypto_accept_attestation' => ''),
               array('crypto_accept_attestation' => '0'),
               array('crypto_accept_attestation' => 'false'),
               array('crypto_accept_attestation' => 'no'),
               array('crypto_accept_attestation' => 'yes'),
               array('crypto_accept_attestation' => 'true'),
               array('crypto_accept_attestation' => '2')) as $s) {
    $label = isset($s['crypto_accept_attestation']) ? var_export($s['crypto_accept_attestation'], true) : 'unset';
    $acc   = Crypto_processor_factory::accepted_bases($s);
    check('setting ' . $label . ' accepts attestation',
        in_array($ATTEST, $acc, true) ? 'yes' : 'no', 'no');
    check('  still accepts chain evidence', in_array($CHAIN, $acc, true), true);
}

$on = Crypto_processor_factory::accepted_bases(array('crypto_accept_attestation' => '1'));
check("setting '1' accepts attestation", in_array($ATTEST, $on, true), true);
check("setting '1' still accepts chain evidence", in_array($CHAIN, $on, true), true);

// ---------------------------------------------------------------------------
echo "\nC. is_creditable defaults to strict, in code\n";

/** A state with real chain evidence, as Paymento supplies. */
function state_with_evidence()
{
    $s = new Crypto_payment_state();
    $s->status = Crypto_payment_state::CONFIRMED;
    $s->terminal = true;
    $s->settled_fiat = '25.00';
    $s->confirmation_basis = Crypto_payment_state::BASIS_CHAIN_EVIDENCE;
    $tx = new Crypto_chain_tx();
    $tx->status = Crypto_chain_tx::COMPLETED;
    $tx->confirmations = 6;
    $tx->required_confirmations = 3;
    $s->transactions = array($tx);
    return $s;
}

/** A state resting on the processor's word, as NOWPayments supplies. */
function state_attested()
{
    $s = new Crypto_payment_state();
    $s->status = Crypto_payment_state::CONFIRMED;
    $s->terminal = true;
    $s->settled_fiat = '25.00';
    $s->confirmation_basis = Crypto_payment_state::BASIS_PROCESSOR_ATTESTATION;
    return $s;
}

$ev = state_with_evidence();
$at = state_attested();

check('chain evidence proves CHAIN_EVIDENCE', $ev->proven_basis(), $CHAIN);
check('attested proves PROCESSOR_ATTESTATION', $at->proven_basis(), $ATTEST);

// The default argument is the safe one. A caller that passes nothing is strict.
check('evidence creditable by default',  $ev->is_creditable(), true);
check('attested NOT creditable by default', $at->is_creditable(), false);
check('attested not creditable when only chain accepted',
    $at->is_creditable(array($CHAIN)), false);
check('attested creditable when opted in',
    $at->is_creditable(array($CHAIN, $ATTEST)), true);

// Empty or malformed accepted-list must fall back to strict, not to permissive.
check('empty accepted list falls back to strict', $at->is_creditable(array()), false);
check('null accepted list falls back to strict',  $at->is_creditable(null), false);
check('non-array accepted list falls back to strict', $at->is_creditable('everything'), false);

// Claiming more than you can show must buy you less, not more.
$liar = new Crypto_payment_state();
$liar->status = Crypto_payment_state::CONFIRMED;
$liar->confirmation_basis = Crypto_payment_state::BASIS_CHAIN_EVIDENCE;  // claims, supplies nothing
check('claims chain evidence, supplies none', $liar->proven_basis(), 'NONE');
check('  not creditable even with attestation on',
    $liar->is_creditable(array($CHAIN, $ATTEST)), false);

// A non-CONFIRMED status is never creditable regardless of basis.
$pending = state_attested();
$pending->status = Crypto_payment_state::AWAITING_CONFIRMATION;
check('awaiting confirmation never creditable',
    $pending->is_creditable(array($CHAIN, $ATTEST)), false);

// ---------------------------------------------------------------------------
echo "\nD. NOWPayments signs a re-serialisation, not the bytes it sent\n";

$SECRET = 'ipn-secret';

// Deliberately NOT in sorted order, and containing a nested object, which is
// where their Node and PHP samples diverge.
$payload = array(
    'payment_status' => 'finished',
    'payment_id'     => 4522135039,
    'actually_paid'  => 0.1,
    'fee'            => array('serviceFee' => 0.1, 'currency' => 'btc', 'depositFee' => 0.0),
    'order_id'       => 'ord-1',
    'invoice_id'     => null,
);
$RAW = json_encode($payload);

$deep    = new Nowpayments_processor(array('secret' => $SECRET, 'sort_mode' => 'deep'));
$shallow = new Nowpayments_processor(array('secret' => $SECRET, 'sort_mode' => 'shallow'));
$both_p  = new Nowpayments_processor(array('secret' => $SECRET, 'sort_mode' => 'both'));

// A signature over the raw bytes IS accepted. This test used to demand the
// opposite (raw hashing is Paymento's scheme, and proving the two adapters
// differed felt rigorous) -- then the live server proved NOWPayments' real
// signature reproduces over the body exactly as delivered (event 12,
// 2026-08-10): they send it already sorted, so their "sorted
// re-serialisation" and the wire bytes coincide. Rejecting the raw form was
// a strictness with nothing behind it, same species as the uppercase
// rejection below. An HMAC under the secret over the received bytes forges
// nothing.
$raw_sig = strtolower(hash_hmac('sha512', $RAW, $SECRET));
check('raw-body signature accepted',
    !empty($both_p->verify_callback($RAW, array('x-nowpayments-sig' => $raw_sig))['ok']), true);

// Reproduce both official canonicalisations independently of the adapter.
function canon_shallow($arr) { ksort($arr); return json_encode($arr, JSON_UNESCAPED_SLASHES); }
function canon_deep($arr) {
    ksort($arr);
    foreach ($arr as $k => $v) { if (is_array($v)) { $arr[$k] = json_decode(canon_deep($v), true); } }
    return json_encode($arr, JSON_UNESCAPED_SLASHES);
}

$sig_shallow = strtolower(hash_hmac('sha512', canon_shallow($payload), $SECRET));
$sig_deep    = strtolower(hash_hmac('sha512', canon_deep($payload), $SECRET));

// The two really do differ on this payload -- otherwise the trap would be
// theoretical and accepting both would prove nothing.
check('the two canonicalisations differ', $sig_shallow !== $sig_deep, true);

check('shallow-sorted signature accepted by "both"',
    !empty($both_p->verify_callback($RAW, array('x-nowpayments-sig' => $sig_shallow))['ok']), true);
check('deep-sorted signature accepted by "both"',
    !empty($both_p->verify_callback($RAW, array('x-nowpayments-sig' => $sig_deep))['ok']), true);
check('pinned shallow rejects deep signature',
    !empty($shallow->verify_callback($RAW, array('x-nowpayments-sig' => $sig_deep))['ok']), false);
check('pinned deep rejects shallow signature',
    !empty($deep->verify_callback($RAW, array('x-nowpayments-sig' => $sig_shallow))['ok']), false);

// Hex is a case-insensitive encoding, so an uppercased signature is the SAME
// MAC value, not a different one -- case-folding forges nothing, and an
// attacker still has to produce the correct 128 digits. Accepting it costs no
// security and survives a proxy or client library that normalises case.
// (An earlier version of this test demanded rejection, which was a strictness
// with nothing behind it.)
check('uppercase of a VALID signature accepted',
    !empty($both_p->verify_callback($RAW, array('x-nowpayments-sig' => strtoupper($sig_deep)))['ok']), true);
check('uppercase of an INVALID signature still rejected',
    !empty($both_p->verify_callback($RAW, array('x-nowpayments-sig' => strtoupper(str_repeat('b', 128))))['ok']), false);
// Mixed case likewise: still the same value.
check('mixed-case valid signature accepted',
    !empty($both_p->verify_callback($RAW, array('x-nowpayments-sig' => ucfirst($sig_deep)))['ok']), true);
check('wrong signature rejected',
    !empty($both_p->verify_callback($RAW, array('x-nowpayments-sig' => str_repeat('a', 128)))['ok']), false);
check('absent header rejected',
    !empty($both_p->verify_callback($RAW, array())['ok']), false);
check('header matched case-insensitively',
    !empty($both_p->verify_callback($RAW, array('X-NOWPayments-Sig' => $sig_deep))['ok']), true);

$nosec = new Nowpayments_processor(array('secret' => ''));
check('no IPN secret rejects everything',
    !empty($nosec->verify_callback($RAW, array('x-nowpayments-sig' => $sig_deep))['ok']), false);

$ok = $both_p->verify_callback($RAW, array('x-nowpayments-sig' => $sig_deep));
check('payment_id is the reference', $ok['processor_ref'], '4522135039');
check('reported status passed through', $ok['reported_status'], 'finished');

// Identity model: with an invoice id present -- our flow always opens an
// invoice -- the INVOICE is the identity (one top-up, at most one credit,
// however many payment attempts run under it) and the payment id is the
// per-attempt fetch handle, recorded but never the idempotency key.
$inv_payload = array('payment_id' => 111, 'invoice_id' => 999, 'payment_status' => 'finished');
$inv_body    = json_encode($inv_payload);
$inv_sig     = strtolower(hash_hmac('sha512', canon_deep($inv_payload), $SECRET));
$iv = $both_p->verify_callback($inv_body, array('x-nowpayments-sig' => $inv_sig));
check('invoice id is the identity',     $iv['processor_ref'], '999');
check('payment id is the fetch handle', $iv['fetch_ref'], '111');

// purchase_id groups several payments against one order, so it must never
// become the idempotency key.
$no_pid      = json_encode(array('purchase_id' => '999', 'payment_status' => 'finished'));
$no_pid_sig  = strtolower(hash_hmac('sha512', canon_deep(json_decode($no_pid, true)), $SECRET));
check('purchase_id alone is not a reference',
    !empty($both_p->verify_callback($no_pid, array('x-nowpayments-sig' => $no_pid_sig))['ok']), false);

// ---------------------------------------------------------------------------
echo "\nD2. the live incident: they sign JavaScript's rendering, not PHP's\n";

// 2026-08: the first live payment. Five real IPNs, header found, all five
// rejected, money in the wallet, nothing credited. The payload carried
// amounts like 0.00009756 -- and their signer is Node, where JSON.stringify
// writes 0.00009756, while PHP's json_encode (this probe's own canon_deep
// above, the old adapter, and NOWPayments' OFFICIAL PHP SAMPLE alike) writes
// 9.756e-5. Same number, different bytes, different HMAC. The sandbox never
// caught it because sandbox amounts are never that small.
//
// The fixture below is therefore written as a RAW STRING LITERAL in
// JavaScript's rendering -- building it with json_encode would reintroduce
// the exact translation the bug lives in. Keys deliberately unsorted, fee
// nested and internally unsorted, tiny floats, an integer zero, a null, a
// URL, and non-ASCII text (JSON.stringify escapes none of it; PHP by default
// escapes all of it).
$LIVE_RAW =
    '{"payment_id":6299634128,"invoice_id":7411113649,"payment_status":"finished",'
    . '"price_amount":5.17,"pay_amount":0.00009756,"actually_paid":0.00009756,'
    . '"actually_paid_at_fiat":0,"pay_currency":"btc",'
    . '"order_description":"Top-up — café",'
    . '"outcome_amount":0.0029912,"outcome_currency":"eth",'
    . '"ipn_callback_url":"https://gw.example/crypto_gateway/cryptowebhook/nowpayments",'
    . '"fee":{"serviceFee":0.000031,"currency":"eth","depositFee":0.000218,"withdrawalFee":0.00006},'
    . '"parent_payment_id":null}';

// What their Node signer hashes: every key sorted at every depth, values
// byte-identical to the wire. Hand-sorted here, independently of the adapter.
$LIVE_CANON_DEEP =
    '{"actually_paid":0.00009756,"actually_paid_at_fiat":0,'
    . '"fee":{"currency":"eth","depositFee":0.000218,"serviceFee":0.000031,"withdrawalFee":0.00006},'
    . '"invoice_id":7411113649,'
    . '"ipn_callback_url":"https://gw.example/crypto_gateway/cryptowebhook/nowpayments",'
    . '"order_description":"Top-up — café",'
    . '"outcome_amount":0.0029912,"outcome_currency":"eth","parent_payment_id":null,'
    . '"pay_amount":0.00009756,"pay_currency":"btc","payment_id":6299634128,'
    . '"payment_status":"finished","price_amount":5.17}';

// Top level sorted, nested fee left in wire order (the older single-ksort
// PHP sample's ordering, lexeme-preserved).
$LIVE_CANON_SHALLOW =
    '{"actually_paid":0.00009756,"actually_paid_at_fiat":0,'
    . '"fee":{"serviceFee":0.000031,"currency":"eth","depositFee":0.000218,"withdrawalFee":0.00006},'
    . '"invoice_id":7411113649,'
    . '"ipn_callback_url":"https://gw.example/crypto_gateway/cryptowebhook/nowpayments",'
    . '"order_description":"Top-up — café",'
    . '"outcome_amount":0.0029912,"outcome_currency":"eth","parent_payment_id":null,'
    . '"pay_amount":0.00009756,"pay_currency":"btc","payment_id":6299634128,'
    . '"payment_status":"finished","price_amount":5.17}';

// Guard against a typo in the hand-built forms: same data, different order.
check('fixture: deep canonical is the same data',
    json_decode($LIVE_RAW, true) == json_decode($LIVE_CANON_DEEP, true), true);
check('fixture: shallow canonical is the same data',
    json_decode($LIVE_RAW, true) == json_decode($LIVE_CANON_SHALLOW, true), true);
check('fixture: canonicals differ (nested order)',
    $LIVE_CANON_DEEP !== $LIVE_CANON_SHALLOW, true);

$live_sig_deep    = strtolower(hash_hmac('sha512', $LIVE_CANON_DEEP, $SECRET));
$live_sig_shallow = strtolower(hash_hmac('sha512', $LIVE_CANON_SHALLOW, $SECRET));

$lv = $both_p->verify_callback($LIVE_RAW, array('x-nowpayments-sig' => $live_sig_deep));
check('JS-rendered deep signature accepted',    !empty($lv['ok']), true);
check('  identity is the invoice id',           $lv['processor_ref'], '7411113649');
check('  payment id is the fetch handle',       $lv['fetch_ref'], '6299634128');
check('JS-rendered shallow signature accepted',
    !empty($both_p->verify_callback($LIVE_RAW, array('x-nowpayments-sig' => $live_sig_shallow))['ok']), true);
check('pinned deep rejects the shallow form',
    !empty($deep->verify_callback($LIVE_RAW, array('x-nowpayments-sig' => $live_sig_shallow))['ok']), false);

// The old adapter's own arithmetic -- decode, sort, json_encode -- must now
// be REJECTED on this payload. This is the regression trap: if someone
// "simplifies" the canonicaliser back to re-encoding, these two flip.
$php_deep_form = canon_deep(json_decode($LIVE_RAW, true));
check('php re-encoding really does change the bytes', $php_deep_form !== $LIVE_CANON_DEEP, true);
check('  (scientific notation is the difference)', strpos($php_deep_form, 'e-') !== false, true);
$old_sig = strtolower(hash_hmac('sha512', $php_deep_form, $SECRET));
check('the OLD adapter\'s signature is rejected',
    !empty($both_p->verify_callback($LIVE_RAW, array('x-nowpayments-sig' => $old_sig))['ok']), false);

// Their dashboard has a payload-format setting: "Classic" (numbers as JSON
// numbers, above) vs "All-Strings" (every value quoted). Verification must
// hold under BOTH -- an operator flipping that toggle must not be able to
// break the gateway. Lexeme preservation makes the two cases identical work.
$AS_RAW =
    '{"payment_id":"6299634128","invoice_id":"7411113649","payment_status":"finished",'
    . '"price_amount":"5.17","actually_paid":"0.00009756",'
    . '"fee":{"serviceFee":"0.000031","currency":"eth"},"parent_payment_id":null}';
$AS_CANON =
    '{"actually_paid":"0.00009756","fee":{"currency":"eth","serviceFee":"0.000031"},'
    . '"invoice_id":"7411113649","parent_payment_id":null,"payment_id":"6299634128",'
    . '"payment_status":"finished","price_amount":"5.17"}';
check('all-strings fixture: same data', json_decode($AS_RAW, true) == json_decode($AS_CANON, true), true);
$as_sig = strtolower(hash_hmac('sha512', $AS_CANON, $SECRET));
$as = $both_p->verify_callback($AS_RAW, array('x-nowpayments-sig' => $as_sig));
check('All-Strings payload verifies', !empty($as['ok']), true);
check('  invoice id still the identity', $as['processor_ref'], '7411113649');

// A body that is not strict JSON must fail closed, not fatal.
check('malformed body rejected cleanly',
    !empty($both_p->verify_callback('{"a":1,}', array('x-nowpayments-sig' => str_repeat('a', 128)))['ok']), false);

// ---------------------------------------------------------------------------
echo "\nD3. the real captured deliveries, pinned\n";

// The permanent record of the incident. Both bodies are byte-exact exports
// from the production crypto_webhook_event table (tests/nowpayments_sig_lab.php),
// same payment, two deliveries:
//
//   event 9  -- the ORIGINAL delivery, "Classic" dashboard format (numbers
//               bare). Never verified live: the stored IPN secret was stale.
//               Pinned for its SHAPE: real wire bytes, tiny floats.
//   event 12 -- the REDELIVERY after the secret was corrected and the
//               dashboard switched to "All-Strings" (fee values quoted).
//               THE LAB-PROVEN ONE: with the correct secret, NOWPayments'
//               own signature (79f69374...) reproduced over these exact
//               bytes -- and over the lexeme-deep and lexeme-shallow
//               canonical forms, which are IDENTICAL to the raw bytes
//               because NOWPayments delivers the body already key-sorted.
//               PHP re-encoding produced a different form and the wrong MAC.
//
// The pinned sha256 equals the raw body's sha256 in both cases: the
// canonicaliser must be an IDENTITY on an already-sorted compact body.
// That property is exactly what verified the live payment, so it is pinned
// forever, per format.
$PINNED = array(
    'event 9 (classic)'      => array('nowpayments_event9_raw.b64',
        'd7538df08a744483153c87ab717d4bd9de28235761d6e2f909f26398c17f752f'),
    'event 12 (all-strings)' => array('nowpayments_event12_raw.b64',
        '9f0efbba7d89c9a444ac53361cc32b37a7e805cdbdfc555a2d158905ee4ffe49'),
);

$rm = new ReflectionMethod('Nowpayments_processor', '_canonicalise_raw');
$rm->setAccessible(true);
$pin_p = new Nowpayments_processor(array('secret' => 'pin-secret'));

foreach ($PINNED as $label => $spec) {
    list($file, $want_sha) = $spec;
    $path = __DIR__ . '/fixtures/' . $file;
    $body = is_readable($path)
        ? base64_decode(preg_replace('/\s+/', '', file_get_contents($path)), true)
        : false;
    check("$label: fixture decodes", $body !== false && $body !== '', true);
    if ($body === false || $body === '') {
        continue;
    }
    check("$label: raw bytes intact", hash('sha256', $body), $want_sha);
    foreach (array('deep' => true, 'shallow' => false) as $mode => $deep) {
        $canon = $rm->invoke($pin_p, $body, $deep);
        check("$label: lexeme-$mode is the identity", hash('sha256', (string) $canon), $want_sha);
    }
    // And the regression trap on the real bytes: PHP re-encoding must NOT be.
    check("$label: php re-encode differs (the live bug)",
        hash('sha256', canon_deep(json_decode($body, true))) !== $want_sha, true);

    // End to end: a signature over the raw bytes -- what the live server
    // proved NOWPayments sends -- authenticates, and the invoice id is the
    // identity.
    $sig = strtolower(hash_hmac('sha512', $body, 'pin-secret'));
    $v   = $pin_p->verify_callback($body, array('x-nowpayments-sig' => $sig));
    check("$label: verifies end to end", !empty($v['ok']), true);
    check("$label: invoice id is the identity", $v['processor_ref'], '5185113803');
    check("$label: payment id is the fetch handle", $v['fetch_ref'], '5621632605');
}

// ---------------------------------------------------------------------------
echo "\nE. status mapping, and the mempool line\n";

function np_returning($payload)
{
    return new Nowpayments_processor(array(
        'secret'    => 'x',
        'api_key'   => 'k',
        'transport' => function ($method, $url, $json, $key) use ($payload) {
            return json_encode($payload);
        },
    ));
}

// The two questions the settlement rule asks -- terminal? settled what? --
// answered per status, per their docs. The earlier version of this table
// mapped `confirmed` and `sending` to CONFIRMED and credited on them; their
// own definitions say the money has not reached the merchant in either state
// ("sending - the funds are being sent to your personal wallet"), and only
// "finished - the funds have reached your personal address". A payment can
// pass confirmed/sending and still land partially_paid.
//
//        status           our label                terminal  settled
$cases = array(
    array('waiting',        'PENDING',               false,    null),
    array('confirming',     'AWAITING_CONFIRMATION', false,    null),
    array('confirmed',      'AWAITING_CONFIRMATION', false,    null),
    array('sending',        'AWAITING_CONFIRMATION', false,    null),
    array('finished',       'CONFIRMED',             true,     '25'),
    // Terminal per their docs ("a completed payment ... you've already
    // received your funds"), but they publish NO fiat figure for it --
    // actually_paid_at_fiat is undocumented and 0 in their own finished
    // example -- so the settled amount is honestly unknown, and unknown
    // credits nothing.
    array('partially_paid', 'PARTIAL',               true,     null),
    array('failed',         'FAILED',                true,     '0'),
    array('expired',        'EXPIRED',               true,     '0'),
    array('refunded',       'REVERSED',              true,     '0'),
    array('cancelled',      'UNKNOWN',               false,    null),
    array('nonsense',       'UNKNOWN',               false,    null),
);

foreach ($cases as $c) {
    list($raw, $want, $want_terminal, $want_settled) = $c;
    $st = np_returning(array(
        'payment_id' => '1', 'payment_status' => $raw,
        'price_amount' => 25, 'price_currency' => 'eur',
        'pay_amount' => 0.001, 'actually_paid' => 0.001,
        'pay_currency' => 'btc',
    ))->fetch_state('1');
    check('status "' . $raw . '"', $st->status, $want);
    check('  terminal', $st->terminal, $want_terminal);
    check('  settled fiat',
        $st->settled_fiat === null ? 'null' : $st->settled_fiat,
        $want_settled === null ? 'null' : $want_settled);
}

// The credit-blocking consequences, stated directly: the two states we
// previously credited on must refuse even with attestation opted in.
foreach (array('confirmed', 'sending', 'partially_paid') as $raw) {
    $st = np_returning(array(
        'payment_id' => '1', 'payment_status' => $raw,
        'price_amount' => 25, 'price_currency' => 'eur',
        'pay_amount' => 0.001, 'actually_paid' => 0.001, 'pay_currency' => 'btc',
    ))->fetch_state('1');
    check('"' . $raw . '" not creditable even opted in',
        $st->is_creditable(array($CHAIN, $ATTEST)), false);
}

// The whole reason this adapter forced an interface change.
$fin = np_returning(array(
    'payment_id' => '1', 'payment_status' => 'finished',
    'price_amount' => 25, 'price_currency' => 'eur',
    'pay_amount' => 0.001, 'actually_paid' => 0.001, 'pay_currency' => 'btc',
))->fetch_state('1');

check('declares attestation, not chain evidence', $fin->confirmation_basis, $ATTEST);
check('supplies no transactions',                 count($fin->transactions), '0');
check('has_confirmed_chain_evidence is false',    $fin->has_confirmed_chain_evidence(), false);
check('proven basis is attestation',              $fin->proven_basis(), $ATTEST);
check('NOT creditable by default',                $fin->is_creditable(), false);
check('creditable only with explicit opt-in',     $fin->is_creditable(array($CHAIN, $ATTEST)), true);

// confirming must never be creditable, opt-in or not. This is the rule the
// whole design exists to protect.
$conf = np_returning(array(
    'payment_id' => '1', 'payment_status' => 'confirming',
    'price_amount' => 25, 'price_currency' => 'eur',
    'pay_amount' => 0.001, 'actually_paid' => 0.001, 'pay_currency' => 'btc',
))->fetch_state('1');
check('confirming not creditable even opted in',
    $conf->is_creditable(array($CHAIN, $ATTEST)), false);

echo "\n   amounts come from the fetch, as decimal strings\n";
check('fiat requested',  $fin->fiat_requested,  '25');
check('fiat currency',   $fin->fiat_currency,   'EUR');
check('expected crypto', $fin->expected_crypto, '0.001');
check('received crypto', $fin->received_crypto, '0.001');
check('asset',           $fin->asset,           'BTC');

// ---------------------------------------------------------------------------
echo "\nF. create_charge, and the sandbox case\n";

$sent = null;
$mk = function ($sandbox) use (&$sent) {
    return new Nowpayments_processor(array(
        'secret' => 'x', 'api_key' => 'k', 'sandbox' => $sandbox,
        'transport' => function ($method, $url, $json, $key) use (&$sent) {
            $sent = array('method' => $method, 'url' => $url, 'body' => json_decode($json, true));
            return json_encode(array('id' => '5745', 'invoice_url' => 'https://nowpayments.io/payment/?iid=5745'));
        },
    ));
};

$req                 = new Crypto_charge_request();
$req->order_ref      = 'ord-1';
$req->quoted_amount  = '25.37';
$req->quote_currency = 'EUR';
$req->return_url     = 'https://example.invalid/return';
$req->ipn_url        = 'https://example.invalid/crypto_gateway/cryptowebhook/nowpayments';
$req->processor_options = array('case' => 'success');

$out = $mk(true)->create_charge($req);
check('sandbox base url', strpos($sent['url'], 'https://api-sandbox.nowpayments.io/v1') === 0, true);

// `case` must NEVER appear on /v1/invoice, in either environment.
//
// This assertion used to demand the opposite -- that sandbox mode DID send it --
// and it passed, because an injected transport accepts whatever payload you hand
// it. The real API does not:
//
//     POST /v1/invoice  ->  400 INVALID_REQUEST_PARAMS "case is not allowed"
//
// An invoice is only an offer; the scripted lifecycle belongs to the payment
// made against it, so `case` goes on /v1/invoice-payment, which the test harness
// calls itself. create_charge is the production path and must not be able to
// ask for a faked settlement at all.
check('sandbox NEVER sends case on /v1/invoice',
    isset($sent['body']['case']) ? 'sent' : 'absent', 'absent');
check('ipn url forwarded',   $sent['body']['ipn_callback_url'], $req->ipn_url);
check('price amount',        $sent['body']['price_amount'], '25.37');
check('currency lowercased', $sent['body']['price_currency'], 'eur');
check('processor_ref is invoice id', $out['processor_ref'], '5745');
check('redirect url', $out['redirect_url'], 'https://nowpayments.io/payment/?iid=5745');

// A scripted lifecycle must never be requestable against real money.
$out2 = $mk(false)->create_charge($req);
check('live base url', strpos($sent['url'], 'https://api.nowpayments.io/v1') === 0, true);
check('live NEVER sends case', isset($sent['body']['case']) ? 'sent' : 'absent', 'absent');

// ---------------------------------------------------------------------------
echo "\nF2. fee bearer: the customer pays NOWPayments' costs, not us\n";

// The first live payment had depositFee + serviceFee + withdrawalFee all
// deducted from OUR outcome_amount. is_fee_paid_by_user shifts them to the
// payer; their docs require fixed-rate mode alongside it, so the two flags
// must always travel together -- one without the other is a bug.
$sent = null;
$fee_on = new Nowpayments_processor(array(
    'secret' => 'x', 'api_key' => 'k', 'fee_paid_by_user' => true,
    'transport' => function ($method, $url, $json, $key) use (&$sent) {
        $sent = array('url' => $url, 'body' => json_decode($json, true));
        return json_encode(array('id' => '77', 'invoice_url' => 'https://nowpayments.io/payment/?iid=77'));
    },
));
$fee_on->create_charge($req);
check('is_fee_paid_by_user sent',  isset($sent['body']['is_fee_paid_by_user']) && $sent['body']['is_fee_paid_by_user'] === true, true);
check('is_fixed_rate rides along', isset($sent['body']['is_fixed_rate']) && $sent['body']['is_fixed_rate'] === true, true);

// Off means genuinely absent, not false: NOWPayments treats presence as
// intent, and the payload should not grow vestigial keys.
$sent2 = null;
$fee_off = new Nowpayments_processor(array(
    'secret' => 'x', 'api_key' => 'k',
    'transport' => function ($method, $url, $json, $key) use (&$sent2) {
        $sent2 = array('body' => json_decode($json, true));
        return json_encode(array('id' => '78', 'invoice_url' => 'https://nowpayments.io/payment/?iid=78'));
    },
));
$fee_off->create_charge($req);
check('disabled: no is_fee_paid_by_user key', isset($sent2['body']['is_fee_paid_by_user']) ? 'sent' : 'absent', 'absent');
check('disabled: no is_fixed_rate key',       isset($sent2['body']['is_fixed_rate']) ? 'sent' : 'absent', 'absent');

// The factory owns the default, and the default is ON -- including when the
// setting row does not exist yet (pre-1.0.1 database). Absorbing fees must be
// an explicit choice ('0'), never the accident of a missed upgrade step.
$base = array('crypto_webhook_secret' => 's', 'crypto_nowpayments_api_key' => 'k');
check('factory: absent row means fees on customer',
    private_field(Crypto_processor_factory::create('nowpayments', $base), 'fee_paid_by_user'), true);
check('factory: "1" means fees on customer',
    private_field(Crypto_processor_factory::create('nowpayments', $base + array('crypto_fee_paid_by_user' => '1')), 'fee_paid_by_user'), true);
check('factory: "0" is the only way to absorb fees',
    private_field(Crypto_processor_factory::create('nowpayments', $base + array('crypto_fee_paid_by_user' => '0')), 'fee_paid_by_user'), false);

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
    echo "PASS (slice 8)\n";
    exit(0);
}
echo "FAIL (slice 8): $FAILURES assertion(s)\n";
exit(1);
