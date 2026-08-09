<?php
/**
 * Crypto Gateway -- run an add-on SQL file EXACTLY as ASTPP's installer does.
 *
 * Mirrors application/modules/addons/controllers/addons.php: explode on ';',
 * array_pop the trailing fragment, run each statement, stop on the first
 * error. install mode does not re-append ';'; uninstall mode does (addons.php
 * differs between the two). This is the fidelity that makes slice 9 a proof of
 * the real install path, not an approximation of it.
 *
 * Usage: php install_sql.php <file> <install|uninstall>
 */
$file = $argv[1]; $mode = isset($argv[2]) ? $argv[2] : 'install';
$m = new mysqli('db','astpp','astpp','astpp');
if ($m->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
$sql = file_get_contents($file);
$sqls = explode(';', $sql);
array_pop($sqls);
$ran = 0;
foreach ($sqls as $s) {
    if ($mode === 'uninstall') { $s = $s . ';'; }
    if (trim($s) === '' || trim($s) === ';') { continue; }
    if (!$m->query($s)) {
        fwrite(STDERR, "ERROR: " . $m->error . "\n  in: " . substr(trim($s),0,80) . "\n");
        exit(1);
    }
    $ran++;
}
echo "ran=$ran\n";
