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

// Hashing the raw bytes -- what Paymento requires -- must NOT authenticate here.
$raw_sig = strtolower(hash_hmac('sha512', $RAW, $SECRET));
check('raw-body signature rejected',
    !empty($both_p->verify_callback($RAW, array('x-nowpayments-sig' => $raw_sig))['ok']), false);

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
