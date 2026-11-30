<?php

declare(strict_types=1);

/*
 * Race test for the last-Admin rule: two Admins deactivate each other at the
 * same moment (two PHP processes released together), 25 rounds. Without the
 * row lock both could succeed and leave no Admin at all.
 *
 *   php tests/concurrency/admin_race.php
 *
 * Runs against the TEST database (must end in _test). Leaves one active
 * Admin behind per run (an Admin can never be removed); AdminTest copes.
 * Expected each round: exactly one deactivation succeeds, one Admin remains.
 */

require dirname(__DIR__, 2) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\AccountService;
use App\Services\AuditService;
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
    [, , $actor, $target, $at] = $argv;
    while (microtime(true) < (float) $at) {
        usleep(200);
    }
    try {
        (new AccountService($db))->deactivate((int) $target, (int) $actor);
        echo 'ok';
    } catch (DomainException) {
        echo 'refused';
    } catch (Throwable $e) {
        echo 'error:' . $e->getMessage();
    }
    exit(0);
}

$adminRole = (int) $db->fetchValue("SELECT id FROM roles WHERE code = 'admin'");
$mk = static function () use ($db, $adminRole): int {
    $u = 'race_adm_' . bin2hex(random_bytes(4));
    return $db->insert('users', ['role_id' => $adminRole, 'username' => $u, 'email' => $u . '@example.test', 'full_name' => 'Race Admin',
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_BCRYPT, ['cost' => 4])]);
};

$rounds = 25;
$bad = [];
$outcomes = ['ok' => 0, 'refused' => 0, 'error' => 0];
for ($r = 1; $r <= $rounds; $r++) {
    $a = $mk();
    $b = $mk();
    // Exactly two active Admins for this round.
    $db->execute('UPDATE users SET is_active = 0, deactivated_at = UTC_TIMESTAMP() WHERE role_id = ? AND is_active = 1 AND id NOT IN (?, ?)', [$adminRole, $a, $b]);
    $at = (string) (microtime(true) + 0.25);
    $procs = [];
    foreach ([[$a, $b], [$b, $a]] as $i => [$actor, $target]) {
        $procs[$i] = proc_open([PHP_BINARY, __FILE__, '--worker', (string) $actor, (string) $target, $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    $res = [];
    foreach ($procs as $i => $p) {
        $res[$i] = trim((string) stream_get_contents($pipes[$i][1]));
        proc_close($p);
        $outcomes[str_starts_with($res[$i], 'error') ? 'error' : $res[$i]]++;
    }
    $left = (int) $db->fetchValue('SELECT COUNT(*) FROM users WHERE role_id = ? AND is_active = 1', [$adminRole]);
    sort($res);
    if ($left !== 1 || $res !== ['ok', 'refused']) {
        $bad[] = "round {$r}: " . implode('/', $res) . ", {$left} active Admins left";
    }
}

$checks = [
    "every round left exactly one active Admin and refused one deactivation ({$rounds} rounds)" => $bad === [],
    "no unexpected errors ({$outcomes['error']})" => $outcomes['error'] === 0,
];
foreach ($bad as $b) {
    fwrite(STDERR, "  {$b}\n");
}
$fail = 0;
foreach ($checks as $label => $ok) {
    echo ($ok ? "  \u{2713} " : "  \u{2717} ") . $label . "\n";
    $fail += $ok ? 0 : 1;
}
echo $fail === 0 ? "Race test passed ({$outcomes['ok']} succeeded, {$outcomes['refused']} refused)\n" : "Race test FAILED\n";
exit($fail === 0 ? 0 : 1);
