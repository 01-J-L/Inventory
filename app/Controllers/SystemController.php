<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\AuditService;
use App\Services\MigrationService;
use App\Services\SchemaVerifier;
use App\Support\SchemaGuard;
use Throwable;

/**
 * POST /system/database-update (Admin: settings.manage). Applies pending
 * migrations from the browser for installs where the command line is
 * inconvenient (WAMP/XAMPP). Same code path as php bin/migrate.php:
 * one migrator at a time (database lock), safe to repeat, audited.
 */
final class SystemController extends Controller
{
    public function databaseUpdate(Request $request): Response
    {
        if ((string) $request->input('backup_confirmed', '') !== '1') {
            Session::flash('message', ['type' => 'danger', 'text' => 'Tick "I have a current backup of the database" first.']);
            return Response::redirect(url('/'));
        }
        @set_time_limit(300);
        $db = Database::instance();
        $log = [];
        try {
            $applied = (new MigrationService($db))->migrate(function (string $m) use (&$log): void {
                $log[] = $m;
            });
        } catch (Throwable $e) {
            AuditService::log('system.database_update_failed', null, null, null, ['error' => Database::safeMessage($e), 'log' => $log]);
            SchemaGuard::forget();
            Session::flash('message', ['type' => 'danger', 'text' => 'The update stopped: ' . mb_substr(Database::safeMessage($e), 0, 300)
                . ' Nothing was lost. Fix the cause and apply it again (completed steps are skipped).']);
            return Response::redirect(url('/'));
        }
        SchemaGuard::forget();
        $check = (new SchemaVerifier($db))->verify();
        AuditService::log('system.database_updated', null, null, null, ['applied' => $applied, 'log' => $log, 'verified' => $check['ok']]);
        Session::flash('message', $check['ok']
            ? ['type' => 'success', 'text' => 'Database updated (' . (implode(', ', $applied) ?: 'nothing pending') . ') and verified. Everything is ready.']
            : ['type' => 'warning', 'text' => 'Update applied, but the check still finds differences. Open System check for details.']);
        return Response::redirect(url('/'));
    }
}
