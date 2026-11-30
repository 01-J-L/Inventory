<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\AuditService;
use App\Services\SettingsService;

/**
 * "My account": profile, own login history, active sessions, password change.
 * Managing other users' accounts is Phase 12 (Admin).
 */
final class AccountController extends Controller
{
    /** GET /account */
    public function index(Request $request): Response
    {
        $user = requireLogin();
        $service = Auth::service();
        return $this->view('account/index', [
            'title' => 'My account',
            'user' => $user,
            'history' => $service->loginHistory((int) $user['id'], 20),
            'sessions' => $service->activeSessions((int) $user['id']),
            'currentSessionId' => (int) $user['session_row_id'],
            'access' => \App\Services\PermissionService::moduleLevels(Auth::permissions()),
        ]);
    }

    /** GET /account/activity : full sign-in history with filters and pages */
    public function activity(Request $request): Response
    {
        $user = requireLogin();
        $v = \App\Core\Validator::make($request->all(), [
            'result' => 'nullable|in:all,success,failed',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'q' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
        ]);
        // Invalid filters are ignored rather than shown as errors on a read-only page.
        $filters = array_intersect_key($request->all(), array_flip(['result', 'from', 'to', 'q']));
        foreach (array_keys($v->errors()) as $bad) {
            unset($filters[$bad]);
        }
        $filters = array_map(static fn ($f) => is_string($f) ? trim($f) : '', $filters);
        $page = $v->fails() && isset($v->errors()['page']) ? 1 : (int) ($request->query('page') ?? 1);

        return $this->view('account/activity', [
            'title' => 'Sign-in activity',
            'pager' => Auth::service()->loginHistoryPage((int) $user['id'], $filters, $page, 20, (string) \App\Core\Config::get('app.timezone')),
            'query' => $filters,
        ]);
    }

    /** GET /account/password */
    public function showPassword(Request $request): Response
    {
        $user = requireLogin();
        return $this->view('account/password', [
            'title' => 'Change password',
            'forced' => (int) $user['must_change_password'] === 1,
            'minLength' => max(8, SettingsService::int('security.password_min_length', 10)),
        ]);
    }

    /** POST /account/password */
    public function updatePassword(Request $request): Response
    {
        $user = requireLogin();
        $errors = Auth::service()->changePassword(
            (int) $user['id'],
            (string) $request->input('current_password', ''),
            (string) $request->input('password', ''),
            (string) $request->input('password_confirmation', '')
        );
        if ($errors !== []) {
            Session::flash('errors', ['password' => $errors]);
            return Response::redirect(route('account.password'));
        }
        Auth::forget();
        $this->flash('success', 'Your password has been changed. Any other sessions have been signed out.');
        return Response::redirect(route('account'));
    }

    /** POST /account/sessions/revoke-others */
    public function revokeOtherSessions(Request $request): Response
    {
        $user = requireLogin();
        $count = Auth::service()->revokeAllSessions((int) $user['id'], (int) $user['session_row_id']);
        AuditService::log('sessions.revoked', 'users', (int) $user['id'], null, ['sessions_signed_out' => $count]);
        $this->flash('success', $count === 0 ? 'No other sessions were active.' : "Signed out of {$count} other session(s).");
        return Response::redirect(route('account'));
    }
}
