<?php
/**
 * Crypto Gateway -- one rate-limiter decision, from its own process.
 *
 * Exists so the limiter's atomicity can be tested for real. Calling allow() in
 * a loop proves nothing about concurrency: the interesting case is many
 * processes racing on the same counter file, which is only reachable by
 * actually starting many processes.
 *
 * Prints "1" if the request was allowed, "0" if it was refused.
 *
 * Usage: php ratelimit_probe.php <dir> <limit> <window> <key>
 *
 * @package crypto_gateway
 * @license AGPL-3.0-or-later
 */

// The library guards against direct script access the way every ASTPP file
// does. This is a deliberate, isolated harness, not a web-reachable path.
define('BASEPATH', __DIR__);

require_once __DIR__
    . '/../web_interface/astpp/application/modules/crypto_gateway/libraries/Crypto_ratelimit.php';

$dir    = isset($argv[1]) ? $argv[1] : sys_get_temp_dir();
$limit  = isset($argv[2]) ? (int) $argv[2] : 10;
$window = isset($argv[3]) ? (int) $argv[3] : 300;
$key    = isset($argv[4]) ? $argv[4] : 'probe';

$rl = new Crypto_ratelimit(array('dir' => $dir, 'limit' => $limit, 'window' => $window));

echo $rl->allow($key) ? "1\n" : "0\n";
