<?php
/**
 * Crypto Gateway -- Paymento adapter checks, offline.
 *
 * Paymento has no sandbox host, so every assertion here is driven from canned
 * payloads through the adapter's injectable transport. Nothing opens a socket.
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */

define('BASEPATH', __DIR__);

require_once __DIR__
    . '/../web_interface/astpp/application/modules/crypto_gateway/libraries/Paymento_processor.php';

$FAILURES = 0;

function check($label, $got, $want)
{
    global $FAILURES;
    $got  = is_bool($got)  ? ($got  ? 'true' : 'false') : (string) $got;
    $want = is_bool($want) ? ($want ? 'true' : 'false') : (string) $want;

    if ($got === $want) {
        printf("  ok    %-48s %s\n", $label, $got);
    } else {
        printf("  FAIL  %-48s got=%s want=%s\n", $label, $got, $want);
        $FAILURES++;
    }
}

$SECRET = 'paymento-test-secret';

/** A callback body in Paymento's documented shape: PascalCase, and no amount. */
$BODY = '{"Token":"d1179e54e58d4e51a285a5c659a2b7ef","PaymentId":20016,'
      . '"OrderId":"etp-3900","OrderStatus":3,"AdditionalData":[]}';

$SIG_UPPER = strtoupper(hash_hmac('sha256', $BODY, $SECRET));
$SIG_LOWER = strtolower($SIG_UPPER);

$p = new Paymento_processor(array('secret' => $SECRET, 'api_key' => 'k'));

echo "==============================================================\n";
echo " slice 3 | Paymento adapter (offline)\n";
echo "==============================================================\n";

// ---------------------------------------------------------------------------
echo "\nA. the signature header, under every documented spelling\n";

// All three come from ONE page of Paymento's documentation. The third is not a
// case variant -- different prefix, different separator.
$spellings = array(
    'X-HMAC-SHA256-SIGNATURE'  => 'docs header table and pseudo-code',
    'X-Hmac-Sha256-Signature'  => 'docs prose',
    'HMAC_SHA256_SIGNATURE'    => 'docs curl example (no X-, underscores)',
    'x-hmac-sha256-signature'  => 'lowercased by the SAPI',
    'HTTP_X_HMAC_SHA256_SIGNATURE_NOT' => 'a name that must NOT match',
);

foreach ($spellings as $name => $note) {
    $res     = $p->verify_callback($BODY, array($name => $SIG_UPPER));
    $matched = !empty($res['ok']);
    $should  = ($note !== 'a name that must NOT match');
    check('header "' . $name . '"', $matched ? 'accepted' : 'rejected',
        $should ? 'accepted' : 'rejected');
}

// ---------------------------------------------------------------------------
echo "\nB. signature comparison\n";

$ok = $p->verify_callback($BODY, array('X-HMAC-SHA256-SIGNATURE' => $SIG_UPPER));
check('valid uppercase signature', !empty($ok['ok']), true);
check('token extracted',           isset($ok['processor_ref']) ? $ok['processor_ref'] : '',
    'd1179e54e58d4e51a285a5c659a2b7ef');

// The official plugins disagree about the wire case: WHMCS and OpenCart
// uppercase, WooCommerce lowercases both sides. Accepting either is what makes
// us immune to which one is actually true.
$lo = $p->verify_callback($BODY, array('X-HMAC-SHA256-SIGNATURE' => $SIG_LOWER));
check('valid lowercase signature', !empty($lo['ok']), true);

check('wrong signature rejected',
    !empty($p->verify_callback($BODY, array('X-HMAC-SHA256-SIGNATURE' => str_repeat('A', 64)))['ok']), false);
check('absent signature rejected',
    !empty($p->verify_callback($BODY, array())['ok']), false);
check('empty signature rejected',
    !empty($p->verify_callback($BODY, array('X-HMAC-SHA256-SIGNATURE' => ''))['ok']), false);

// A signature valid for a DIFFERENT body must not authenticate this one.
$other = '{"Token":"aaaa","OrderStatus":8}';
check('signature bound to its own body',
    !empty($p->verify_callback($BODY, array('X-HMAC-SHA256-SIGNATURE' => strtoupper(hash_hmac('sha256', $other, $SECRET))))['ok']),
    false);

// With no secret configured nothing can be authenticated, so nothing may pass.
$nosecret = new Paymento_processor(array('secret' => '', 'api_key' => 'k'));
check('no secret configured rejects all',
    !empty($nosecret->verify_callback($BODY, array('X-HMAC-SHA256-SIGNATURE' => $SIG_UPPER))['ok']), false);

// Authenticated but unparseable, and authenticated but tokenless, are both
// refused -- a valid MAC over garbage is still garbage.
$bad_sig = strtoupper(hash_hmac('sha256', 'not json', $SECRET));
check('valid signature over non-JSON rejected',
    !empty($p->verify_callback('not json', array('X-HMAC-SHA256-SIGNATURE' => $bad_sig))['ok']), false);

$no_token      = '{"OrderStatus":8}';
$no_token_sig  = strtoupper(hash_hmac('sha256', $no_token, $SECRET));
check('valid signature without Token rejected',
    !empty($p->verify_callback($no_token, array('X-HMAC-SHA256-SIGNATURE' => $no_token_sig))['ok']), false);

// ---------------------------------------------------------------------------
echo "\nC. order status mapping\n";

/** Build an adapter whose verify call returns $payload. No network. */
function adapter_returning($payload)
{
    return new Paymento_processor(array(
        'secret'    => 'x',
        'api_key'   => 'k',
        'transport' => function ($url, $json, $key) use ($payload) {
            return json_encode($payload);
        },
    ));
}

function settled($status, $tx_status, $conf, $required)
{
    return array(
        'success' => true,
        'message' => '',
        'body'    => array(
            'token'       => 'tok',
            'orderId'     => 'ord',
            'orderStatus' => $status,
            'settlement'  => array(
                'requestedFiatAmount'  => 25.0,
                'expectedCryptoAmount' => 0.00185479,
                'receivedCryptoAmount' => 0.00185479,
                'asset'                => 'USDT',
                'network'              => 'Tron',
                'transactions'         => array(array(
                    'txHash'                => 'abc',
                    'amount'                => 0.00185479,
                    'status'                => $tx_status,
                    'confirmations'         => $conf,
                    'requiredConfirmations' => $required,
                )),
            ),
        ),
    );
}

$cases = array(
    // status,        tx,           conf, req, expected status,      creditable
    array(0,          'Pending',    0,  3, 'PENDING',               false),
    array(1,          'Pending',    0,  3, 'PENDING',               false),
    array(2,          'Mempool',    0,  3, 'PENDING',               false),
    array(3,          'Mempool',    0,  3, 'AWAITING_CONFIRMATION', false),
    array(4,          'Pending',    0,  3, 'EXPIRED',               false),
    array(5,          'Pending',    0,  3, 'FAILED',                false),
    array(7,          'Completed',  3,  3, 'AWAITING_CONFIRMATION', false),
    array(8,          'Completed',  3,  3, 'CONFIRMED',             true),
    array(9,          'Pending',    0,  3, 'FAILED',                false),
    array('Approve',  'Completed',  3,  3, 'CONFIRMED',             true),
    array('Revert',   'Revert',     3,  3, 'REVERSED',              false),
    // The two documented gaps. Neither is guessed.
    array(6,          'Completed',  3,  3, 'UNKNOWN',               false),
    array('Unheardof','Completed',  3,  3, 'UNKNOWN',               false),
);

foreach ($cases as $c) {
    list($status, $txs, $conf, $req, $want_status, $want_creditable) = $c;
    $state = adapter_returning(settled($status, $txs, $conf, $req))->fetch_state('tok');
    check('status ' . var_export($status, true) . ' maps to', $state->status, $want_status);
    check('  creditable', $state->is_creditable(), $want_creditable);
}

echo "\n   chain evidence still gates a CONFIRMED order\n";

// Approve, but the chain has not caught up. Approve alone must not be enough:
// Paymento's Speed field may have been silently ignored.
$short = adapter_returning(settled(8, 'Completed', 1, 3))->fetch_state('tok');
check('Approve with 1 of 3 confirmations', $short->is_creditable(), false);

$mempool = adapter_returning(settled(8, 'Mempool', 9, 3))->fetch_state('tok');
check('Approve but tx still in mempool', $mempool->is_creditable(), false);

// requiredConfirmations null means the processor did not say. Unknown is not
// the same as satisfied.
$unknown_req = adapter_returning(settled(8, 'Completed', 50, null))->fetch_state('tok');
check('Approve, required confirmations unknown', $unknown_req->is_creditable(), false);

// confirmations null (documented when height data is unavailable) must fail
// closed, not sail through as a large number.
$null_conf = adapter_returning(settled(8, 'Completed', null, 3))->fetch_state('tok');
check('Approve, confirmations unknown', $null_conf->is_creditable(), false);

// No settlement at all -- no transactions, so no evidence.
$no_settle = adapter_returning(array(
    'success' => true, 'message' => '',
    'body' => array('orderStatus' => 8),
))->fetch_state('tok');
check('Approve with no settlement block', $no_settle->is_creditable(), false);

echo "\n   an invalid token is not a failed payment\n";

// success:false is the normal mid-payment case, so it must not be read as
// "bad token". Only the message and the missing settlement identify that.
$invalid = adapter_returning(array(
    'success' => false, 'message' => 'Invalid Token',
    'body' => array('token' => '', 'orderId' => '', 'orderStatus' => 'Initialize'),
))->fetch_state('tok');
check('invalid token maps to', $invalid->status, 'UNKNOWN');

$not_yet = adapter_returning(settled(3, 'Mempool', 0, 3));
$not_yet_state = $not_yet->fetch_state('tok');
check('success:false mid-payment is not UNKNOWN', $not_yet_state->status, 'AWAITING_CONFIRMATION');

echo "\n   amounts survive as decimal strings\n";
$amt = adapter_returning(settled(8, 'Completed', 3, 3))->fetch_state('tok');
check('fiat requested',  $amt->fiat_requested,  '25');
check('expected crypto', $amt->expected_crypto, '0.00185479');
check('asset',           $amt->asset,           'USDT');
check('network',         $amt->network,         'Tron');

echo "\n   the two settlement questions, answered in Paymento's terms\n";
check('Approve is terminal',           $amt->terminal, true);
check('Approve settled fiat',          $amt->settled_fiat, '25');
// Paid(7) means the chain confirmed but their verify has not moved it to
// Approve -- still in motion, so not terminal and no settled figure.
$paid7 = adapter_returning(settled(7, 'Completed', 3, 3))->fetch_state('tok');
check('Paid(7) is NOT terminal',       $paid7->terminal, false);
check('Paid(7) settled fiat is null',  $paid7->settled_fiat === null, true);
$rej = adapter_returning(settled(9, 'Pending', 0, 3))->fetch_state('tok');
check('Reject is terminal, settled 0', $rej->terminal && $rej->settled_fiat === '0', true);

// ---------------------------------------------------------------------------
echo "\nD. create_charge never asks for mempool acceptance\n";

$sent = null;
$charge_adapter = new Paymento_processor(array(
    'secret'    => 'x',
    'api_key'   => 'k',
    'transport' => function ($url, $json, $key) use (&$sent) {
        $sent = array('url' => $url, 'body' => json_decode($json, true), 'key' => $key);
        return json_encode(array(
            'success' => true, 'message' => 'ok',
            'body'    => 'd1179e54e58d4e51a285a5c659a2b7ef',
        ));
    },
));

$req                 = new Crypto_charge_request();
$req->order_ref      = 'ord-1';
$req->quoted_amount  = '25.37';
$req->quote_currency = 'EUR';
$req->return_url     = 'https://example.invalid/return';

$out = $charge_adapter->create_charge($req);

check('endpoint', $sent['url'], 'https://api.paymento.io/v1/payment/request');
check('api key sent', $sent['key'], 'k');

// All three spellings, because four sources disagree and sending one is a bet.
check('Speed sent',     isset($sent['body']['Speed'])     ? $sent['body']['Speed']     : 'absent', '1');
check('speed sent',     isset($sent['body']['speed'])     ? $sent['body']['speed']     : 'absent', '1');
check('riskSpeed sent', isset($sent['body']['riskSpeed']) ? $sent['body']['riskSpeed'] : 'absent', '1');

// The one value that must never appear. 0 accepts mempool transactions.
//
// Counting only the fields set to 0 would pass when NO speed field was sent at
// all -- a count of zero either way -- so presence is asserted alongside it.
// An absent Speed field is exactly the failure mode this whole hedge exists to
// prevent: Paymento would fall back to the enum default of 0.
$present = 0;
$zero    = 0;
foreach (array('Speed', 'speed', 'riskSpeed') as $k) {
    if (isset($sent['body'][$k])) {
        $present++;
        if ((int) $sent['body'][$k] === 0) {
            $zero++;
        }
    }
}
check('all three speed spellings present', $present, '3');
check('no speed field set to 0 (mempool)', $zero, '0');

check('fiat amount',   $sent['body']['fiatAmount'],   '25.37');
check('fiat currency', $sent['body']['fiatCurrency'], 'EUR');
check('order id',      $sent['body']['orderId'],      'ord-1');
check('processor_ref is the token', $out['processor_ref'], 'd1179e54e58d4e51a285a5c659a2b7ef');
check('redirect url', $out['redirect_url'],
    'https://app.paymento.io/gateway?token=d1179e54e58d4e51a285a5c659a2b7ef');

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
    echo "PASS (slice 3 adapter)\n";
    exit(0);
}
echo "FAIL (slice 3 adapter): $FAILURES assertion(s)\n";
exit(1);
