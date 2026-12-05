<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\MigrationService;
use Throwable;

/**
 * Stops the application from assuming a database update has been applied.
 *
 * When the code is newer than the database (a migration file exists that is
 * not recorded in schema_migrations), signed-in pages show "Database update
 * required" instead of failing with SQL errors such as
 * "Unknown column 'p.distributor_price'" or "Table '…product_cost_history'
 * doesn't exist". An Admin can apply the update from that page or run
 * php bin/migrate.php. The check is one small query per request.
 */
final class SchemaGuard
{
    /** @var list<string>|null */
    private static ?array $pending = null;

    private static ?Database $db = null;

    /** Tests point the guard at the test database (production uses the application database). */
    public static function useDatabase(?Database $db): void
    {
        self::$db = $db;
        self::$pending = null;
    }

    /** @return list<string> migrations not yet applied ([] when up to date or when the check itself cannot run) */
    public static function pending(): array
    {
        if (self::$pending === null) {
            try {
                self::$pending = (new MigrationService(self::$db ?? Database::instance()))->pending();
            } catch (Throwable) {
                self::$pending = [];   // database unreachable: the normal error handling reports that
            }
        }
        return self::$pending;
    }

    public static function forget(): void
    {
        self::$pending = null;
    }

    /** True for a "table or column does not exist" error (SQLSTATE 42S02 / 42S22). */
    public static function isMissingStructure(Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof \PDOException && in_array((string) ($x->errorInfo[0] ?? $x->getCode()), ['42S02', '42S22'], true)) {
                return true;
            }
        }
        return false;
    }

    /** The 503 "Database update required" page (or JSON). */
    public static function response(?Request $request, ?string $reference = null, ?string $detail = null): Response
    {
        $pending = self::pending();
        $wantsJson = $request !== null && str_contains((string) $request->header('Accept'), 'application/json');
        $message = $pending !== []
            ? 'The database has not been updated for this version of the system yet.'
            : 'The database structure does not match this version of the system.';
        if ($wantsJson) {
            return Response::json(['status' => 503, 'message' => $message, 'pending' => $pending], 503)->header('Retry-After', '120');
        }
        $canUpdate = function_exists('hasPermission') && isLoggedIn() && hasPermission('settings.manage');
        try {
            $html = View::render('errors/update_required', [
                'title' => 'Database update required',
                'message' => $message,
                'pending' => $pending,
                'reference' => $reference,
                'detail' => $detail,
                'canUpdate' => $canUpdate,
                'flash' => Session::getFlash('message'),
            ], 'layouts/minimal');
        } catch (Throwable) {
            $html = '<!doctype html><meta charset="utf-8"><title>Database update required</title><p>'
                . htmlspecialchars($message . ' Run: php bin/migrate.php', ENT_QUOTES, 'UTF-8') . '</p>';
        }
        return Response::html($html, 503)->header('Retry-After', '120');
    }
}
