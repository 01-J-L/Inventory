<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Services\HealthCheckService;

/**
 * GET /health        - readable report (HTML)
 * GET /health?format=json or Accept: application/json - machine-readable
 *
 * In production (APP_ENV=production, APP_DEBUG=false) only "ok"/"fail" is
 * returned, so server details are not exposed to the public.
 */
final class HealthController extends Controller
{
    private function mayViewDetails(): bool
    {
        if (currentUser() !== null) {
            return hasPermission('settings.view');
        }
        try {
            return !(new \App\Services\AdminSetupService(\App\Core\Database::instance()))->activeAdminExists();
        } catch (\Throwable) {
            // No database yet: the details are what the installer needs to fix it.
            // In production a database outage must not show the set-up to the network.
            return Config::get('app.env') !== 'production';
        }
    }

    public function index(Request $request): Response
    {
        $result = (new HealthCheckService())->run();
        $status = $result['ready'] ? 200 : 503;

        // Full details only for those who may see settings, or while the
        // system has no Admin yet (first installation). Everyone else gets
        // ok/fail, whatever APP_ENV says (Phase 14: a shop PC left in
        // "local" mode must not show its set-up to the whole network).
        $public = !$this->mayViewDetails();
        $asJson = $request->query('format') === 'json' || $request->wantsJson();

        if ($public) {
            return $this->json(['status' => $result['ready'] ? 'ok' : 'fail'], $status);
        }

        if ($asJson) {
            return $this->json([
                'status' => $result['ready'] ? 'ok' : 'fail',
                'checked_at' => now_local()->format(DATE_ATOM),
                'checks' => $result['checks'],
            ], $status);
        }

        $counts = array_count_values(array_column($result['checks'], 'status')) + ['pass' => 0, 'warn' => 0, 'fail' => 0];

        return $this->view('health/index', [
            'title' => 'System check',
            'ready' => $result['ready'],
            'checks' => $result['checks'],
            'counts' => $counts,
        ], $status);
    }
}
