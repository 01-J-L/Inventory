<?php

declare(strict_types=1);

/*
 * Brute-force race test: 30 wrong passwords for ONE account, sent by 30
 * processes at the same moment (as a script would over many connections).
 * The account must lock after security.login_max_attempts (5) password
 * checks: no more than 5 attempts may actually be compared with the hash.
 *
 *   php tests/concurrency/login_race.php
 *
 * Runs against the TEST database (must end in _test).
 */

require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\AuditService;
use App\Services\AuthService;
use App\Services\SettingsService;

App::boot();
restore_exception_handler();

$name = (string) (env('DB_TEST_DATABASE') ?: Config::get('database.database') . '_test');
if (!str_ends_with($name, '_test')) {
    fwrite(STDERR, "Refused: test database name must end in _test ({$name}).\n");
    exit(1);
}
$db = new Database(['database' => $name] + (array) Config::get('database'));
AuditService::useDatabase($db);
SettingsService::useDatabase($db);

if (($argv[1] ?? '') === '--worker') {
    [, , $user, $at, $ip] = $argv;
    while (microtime(true) < (float) $at) {
        usleep(100);
    }
    echo (new AuthService($db))->attempt($user, 'wrong-password-' . $ip, $ip)['status'];
    exit(0);
}

$user = 'race_login_' . bin2hex(random_bytes(3));
$id = $db->insert('users', ['role_id' => (int) $db->fetchValue("SELECT id FROM roles WHERE code = 'warehouse'"), 'username' => $user,
    'email' => $user . '@example.test', 'full_name' => 'Race Login', 'password_hash' => password_hash('Right-Pass-2026', PASSWORD_DEFAULT)]);
$max = SettingsService::int('security.login_max_attempts', 5);
$at = (string) (microtime(true) + 0.4);
$procs = [];
for ($i = 0; $i < 30; $i++) {
    // Different addresses, so the per-address throttle does not hide the per-account limit.
    $procs[$i] = proc_open([PHP_BINARY, __FILE__, '--worker', $user, $at, '10.9.' . intdiv($i, 250) . '.' . ($i % 250 + 1)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
$statuses = [];
foreach ($procs as $i => $p) {
    $statuses[] = trim((string) stream_get_contents($pipes[$i][1])) ?: trim((string) stream_get_contents($pipes[$i][2]));
    proc_close($p);
}
$checked = (int) $db->fetchValue("SELECT COUNT(*) FROM login_attempts WHERE user_id = ? AND failure_reason = 'bad_password'", [$id]);
$locked = $db->fetchValue('SELECT locked_until FROM users WHERE id = ?', [$id]) !== null;
$counts = array_count_values($statuses);
ksort($counts);
echo '  answers: ' . json_encode($counts) . "\n";
$checks = [
    "at most {$max} passwords were actually checked ({$checked})" => $checked <= $max,
    'the account is locked afterwards' => $locked,
    'no errors' => !preg_grep('/rror|xception/', $statuses),
];
$fail = 0;
foreach ($checks as $label => $ok) {
    echo ($ok ? "  \u{2713} " : "  \u{2717} ") . $label . "\n";
    $fail += $ok ? 0 : 1;
}
echo $fail === 0 ? "Race test passed\n" : "Race test FAILED\n";
exit($fail === 0 ? 0 : 1);
