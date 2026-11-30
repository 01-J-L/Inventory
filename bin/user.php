<?php

declare(strict_types=1);

/*
 * Account administration from the command line (until the User Management
 * screens arrive in Phase 12).
 *
 *   php bin/user.php list
 *   php bin/user.php create      <username> <role> --name="Full Name" --email=user@example.com
 *   php bin/user.php role        <username> <role>      roles: warehouse, finance, owner, admin
 *   php bin/user.php unlock      <username>
 *   php bin/user.php deactivate  <username>
 *   php bin/user.php activate    <username>
 *   php bin/user.php reset-link  <username>   prints a one-time link valid for 24 hours
 *
 * Every change is written to the audit trail (actor: system / command line).
 */

if (PHP_SAPI !== 'cli') {
    exit('Run this script from the command line.');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Services\AccountService;
use App\Services\PasswordResetService;

App::boot();
restore_exception_handler();

$positional = array_values(array_filter(array_slice($argv, 1), static fn ($a) => !str_starts_with($a, '--')));
$command = $positional[0] ?? '';
$username = $positional[1] ?? '';
$roleArg = $positional[2] ?? '';
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(name|email)=(.*)$/s', $a, $m)) {
        $opts[$m[1]] = $m[2];
    }
}

$usage = "Usage:\n  php bin/user.php list\n  php bin/user.php create <username> <role> --name=\"Full Name\" --email=you@example.com\n"
    . "  php bin/user.php role <username> <role>\n  php bin/user.php unlock|deactivate|activate|reset-link <username>\n"
    . "Roles: warehouse, finance, owner, admin\n";

try {
    $db = Database::instance();

    if ($command === 'list') {
        $rows = $db->fetchAll(
            'SELECT u.username, u.full_name, r.name AS role, u.is_active, u.locked_until, u.must_change_password, u.last_login_at
               FROM users u JOIN roles r ON r.id = u.role_id ORDER BY u.username'
        );
        if ($rows === []) {
            echo "No users yet. Create the first Admin with: php bin/install.php\n";
            exit(0);
        }
        printf("%-20s %-24s %-16s %-10s %s\n", 'USERNAME', 'NAME', 'ROLE', 'STATUS', 'LAST SIGN-IN (Manila)');
        foreach ($rows as $r) {
            $status = (int) $r['is_active'] !== 1 ? 'inactive'
                : (($r['locked_until'] !== null && strtotime($r['locked_until'] . ' UTC') > time()) ? 'LOCKED' : 'active');
            if ((int) $r['must_change_password'] === 1 && $status === 'active') {
                $status = 'pw-change';
            }
            printf("%-20s %-24s %-16s %-10s %s\n", $r['username'], mb_substr($r['full_name'], 0, 24), $r['role'], $status,
                $r['last_login_at'] ? local_datetime($r['last_login_at'], 'Y-m-d H:i') : 'never');
        }
        exit(0);
    }

    if ($command === 'create') {
        if ($username === '' || $roleArg === '' || !isset($opts['name'], $opts['email'])) {
            fwrite(STDERR, $usage);
            exit(1);
        }
        $created = (new AccountService($db))->create($username, $roleArg, $opts['name'], $opts['email']);
        echo "Created {$username} ({$roleArg}).\n\n  One-time password:  {$created['password']}\n\n";
        echo "Shown only now. The user must choose their own password at first sign-in.\n";
        exit(0);
    }

    if (!in_array($command, ['unlock', 'deactivate', 'activate', 'reset-link', 'role'], true) || $username === '') {
        fwrite(STDERR, $usage);
        exit(1);
    }

    $userId = $db->fetchValue('SELECT id FROM users WHERE username = ?', [$username]);
    if ($userId === null) {
        fwrite(STDERR, "No user named '{$username}'.\n");
        exit(1);
    }
    $userId = (int) $userId;
    $accounts = new AccountService($db);

    switch ($command) {
        case 'role':
            if ($roleArg === '') {
                fwrite(STDERR, $usage);
                exit(1);
            }
            $accounts->changeRole($userId, $roleArg);
            echo "{$username} is now '{$roleArg}'. Their sessions were ended; they sign in again under the new role.\n";
            break;
        case 'unlock':
            $accounts->unlock($userId);
            echo "Unlocked {$username}. They can sign in again now.\n";
            break;
        case 'deactivate':
            $accounts->deactivate($userId);
            echo "Deactivated {$username} and signed them out everywhere.\n";
            break;
        case 'activate':
            $accounts->activate($userId);
            echo "Activated {$username}.\n";
            break;
        case 'reset-link':
            // The setup tool counts as an Admin-issued link (24-hour validity).
            $adminId = (int) ($db->fetchValue(
                "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id WHERE r.code = 'admin' AND u.is_active = 1 ORDER BY u.id LIMIT 1"
            ) ?? 0);
            $token = (new PasswordResetService($db))->issue($userId, $adminId > 0 ? $adminId : null);
            $base = rtrim((string) Config::get('app.url'), '/');
            echo "One-time password-reset link for {$username}:\n\n  {$base}/reset-password/{$token}\n\n";
            echo "Give it to the user privately. It works once and replaces any earlier link.\n";
            break;
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: ' . Database::safeMessage($e) . PHP_EOL);
    exit(1);
}
