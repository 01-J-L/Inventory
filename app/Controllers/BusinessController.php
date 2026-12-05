<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Business;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Services\AuditService;

/**
 * POST /business/switch : Owner and Admin choose MAIN or KMB.
 * Route middleware 'role:owner,admin' refuses everyone else on the server;
 * staff never see the switcher and always work in their home business.
 * Switching changes only which records are shown; it never moves, merges
 * or edits any record.
 */
final class BusinessController extends Controller
{
    public function switch(Request $request): Response
    {
        $user = requireLogin();
        $db = Auth::service()->database();
        $raw = (string) $request->input('business_id', '');
        if (!ctype_digit($raw)) {
            $this->abort(422, 'Choose MAIN or KMB.');
        }
        $from = Business::id();
        try {
            Business::choose((int) $raw, $db);
        } catch (\DomainException $e) {
            $this->abort(422, $e->getMessage());
        }
        $to = Business::id();
        if ($from !== $to) {
            AuditService::log('business.switched', 'businesses', $to, ['business' => Business::info($from, $db)['code'] ?? null],
                ['business' => Business::info($to, $db)['code'] ?? null], $db, (int) $user['id']);
        }
        $this->flash('success', 'Now working in ' . (Business::info($to, $db)['code'] ?? 'MAIN') . '.');
        return Response::redirect($this->landing($request));
    }

    /**
     * Back to the same kind of page in the other business. A record page
     * (/sales/12) belongs to one business, so it falls back to its list (/sales).
     */
    private function landing(Request $request): string
    {
        $back = $request->back(route('home'));
        $path = (string) parse_url($back, PHP_URL_PATH);
        $base = rtrim(\App\Core\App::basePath(), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base)) ?: '/';
        }
        if (preg_match('#^(/[a-z-]+)(?:/[a-z-]+)*/\d+(?:/|$)#', $path, $m)) {
            return url($m[1]);
        }
        return url(safe_next($path));
    }
}
