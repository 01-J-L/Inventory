<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\AccountService;
use App\Services\PasswordResetService;
use App\Services\PermissionAdminService;
use App\Services\ReportService;

/**
 * User Management (Phase 12). Admin: full access. Owner: read-only (the
 * routes for changes need users.manage). Finance and Warehouse: none.
 */
final class UserController extends Controller
{
    private function accounts(): AccountService
    {
        return new AccountService(Database::instance());
    }

    /** @return array<string, mixed> */
    private function userOr404(Request $request): array
    {
        return $this->accounts()->find((int) $request->param('id')) ?? $this->abort(404, 'User not found.');
    }

    /** One-time secrets are shown in the response itself, never stored in the session, and never cached. */
    private function secretPage(array $data): Response
    {
        return $this->view('users/secret', $data)
            ->header('Cache-Control', 'no-store, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'role', 'status']);
        $accounts = $this->accounts();
        return $this->view('users/index', [
            'title' => 'Users',
            'pager' => $accounts->search($filters, $this->page($request)),
            'query' => $filters,
            'roles' => $accounts->roles(),
            'requests' => $accounts->openResetRequests(),
            'canManage' => hasPermission('users.manage'),
            'adminCount' => $accounts->activeAdminCount(),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->view('users/form', ['title' => 'Add a user', 'user' => [], 'roles' => $this->accounts()->roles(),
            'businesses' => \App\Core\Business::all(\App\Core\Auth::service()->database())]);
    }

    public function store(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $v = \App\Core\Validator::make($request->all(), [
                'username' => 'required|alpha_dash|min:3|max:50',
                'full_name' => 'required|string|min:2|max:120',
                'email' => 'required|email|max:190',
                'role' => 'required|in:' . implode(',', array_keys($this->accounts()->roles())),
            ], ['full_name' => 'Full name', 'role' => 'Role']);
            if ($v->fails()) {
                $old = $request->all();
                unset($old['_token']);
                throw new \App\Exceptions\ValidationException($v->errors(), $old);
            }
            $r = $this->accounts()->create(
                strtolower(trim((string) $request->input('username'))),
                (string) $request->input('role'),
                (string) $request->input('full_name'),
                (string) $request->input('email'),
                $this->actorId(),
                ctype_digit((string) $request->input('business_id', '')) ? (int) $request->input('business_id') : null
            );
            $user = $this->accounts()->find($r['id']);
            return $this->secretPage([
                'title' => 'User added',
                'user' => $user,
                'kind' => 'password',
                'secret' => $r['password'],
                'intro' => 'The account is ready. Give this one-time password to ' . $user['full_name'] . ' privately.',
            ]);
        }, 'users.create');
    }

    public function show(Request $request): Response
    {
        $user = $this->userOr404($request);
        $id = (int) $user['id'];
        $filters = $this->filters($request, ['result', 'from', 'to', 'q']);
        $auth = Auth::service();
        $reports = new ReportService(Database::instance(), timezone: (string) Config::get('app.timezone', 'Asia/Manila'));
        return $this->view('users/show', [
            'title' => $user['full_name'],
            'user' => $user,
            'history' => $auth->loginHistoryPage($id, $filters, $this->page($request), 15, (string) Config::get('app.timezone')),
            'query' => $filters,
            'sessions' => $auth->activeSessions($id),
            'didAudit' => hasPermission('audit.view') ? $reports->audit(['user' => (string) $id], 1, 8)['data'] : null,
            'aboutAudit' => hasPermission('audit.view') ? $reports->audit(['entity' => 'users', 'entity_id' => (string) $id], 1, 8)['data'] : null,
            'canManage' => hasPermission('users.manage'),
            'isSelf' => $id === $this->actorId(),
            'isLastAdmin' => $user['role'] === 'admin' && (int) $user['is_active'] === 1 && $this->accounts()->activeAdminCount() === 1,
        ]);
    }

    public function edit(Request $request): Response
    {
        $user = $this->userOr404($request);
        return $this->view('users/form', [
            'title' => 'Edit ' . $user['full_name'],
            'user' => $user,
            'roles' => $this->accounts()->roles(),
            'businesses' => \App\Core\Business::all(\App\Core\Auth::service()->database()),
            'isSelf' => (int) $user['id'] === $this->actorId(),
        ]);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->userOr404($request);
            $this->accounts()->update($id, $request->only(['full_name', 'email', 'role', 'business_id']), $this->actorId());
            $this->flash('success', 'User saved.');
            return $this->redirectTo('users.show', ['id' => $id]);
        }, 'users.edit', ['id' => $id]);
    }

    public function status(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $user = $this->userOr404($request);
            $status = (string) $request->input('status');
            if ($status === 'inactive') {
                $this->accounts()->deactivate($id, $this->actorId());
                $this->flash('success', $user['full_name'] . ' is deactivated and signed out everywhere.');
            } elseif ($status === 'active') {
                $this->accounts()->activate($id, $this->actorId());
                $this->flash('success', $user['full_name'] . ' can sign in again.');
            } else {
                throw new \DomainException('Choose activate or deactivate.');
            }
            return $this->redirectTo('users.show', ['id' => $id]);
        }, 'users.show', ['id' => $id]);
    }

    public function unlock(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $user = $this->userOr404($request);
            $this->accounts()->unlock($id, $this->actorId());
            $this->flash('success', $user['full_name'] . ' is unlocked.');
            return $this->redirectTo('users.show', ['id' => $id]);
        }, 'users.show', ['id' => $id]);
    }

    public function resetPassword(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $user = $this->userOr404($request);
            $password = $this->accounts()->resetPassword($id, $this->actorId());
            return $this->secretPage([
                'title' => 'Password reset',
                'user' => $user,
                'kind' => 'password',
                'secret' => $password,
                'intro' => $user['full_name'] . ' was signed out everywhere. Give them this one-time password privately.',
            ]);
        }, 'users.show', ['id' => $id]);
    }

    public function resetLink(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $user = $this->userOr404($request);
            if ($id === $this->actorId()) {
                throw new \DomainException('Change your own password under My account.');
            }
            try {
                $token = (new PasswordResetService(Database::instance()))->issue($id, $this->actorId(), $request->ip());
            } catch (\RuntimeException $e) {
                throw new \DomainException($e->getMessage());
            }
            $base = rtrim((string) Config::get('app.url'), '/');
            return $this->secretPage([
                'title' => 'Password-reset link',
                'user' => $user,
                'kind' => 'link',
                'secret' => $base . '/reset-password/' . $token,
                'intro' => 'Send this link to ' . $user['full_name'] . ' privately. They choose their own password with it. Their current password keeps working until then.',
                'hours' => \App\Services\SettingsService::int('security.admin_reset_link_hours', 24),
            ]);
        }, 'users.show', ['id' => $id]);
    }

    public function signOut(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $user = $this->userOr404($request);
            $n = $this->accounts()->signOutEverywhere($id, $this->actorId());
            $this->flash('success', $user['full_name'] . ' was signed out of ' . $n . ' ' . ($n === 1 ? 'session' : 'sessions') . '.');
            return $this->redirectTo('users.show', ['id' => $id]);
        }, 'users.show', ['id' => $id]);
    }

    // ---------------------------------------------------------------- permissions

    public function permissions(Request $request): Response
    {
        $svc = new PermissionAdminService(Database::instance());
        return $this->view('users/permissions', [
            'title' => 'Roles and permissions',
            'matrix' => $svc->matrix(),
            'differences' => $svc->differences(),
            'canManage' => hasPermission('users.manage'),
        ]);
    }

    public function updatePermissions(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $role = (string) $request->param('role');
            $codes = $request->input('permissions');
            $r = (new PermissionAdminService(Database::instance()))->setRole($role, is_array($codes) ? array_values($codes) : [], $this->actorId());
            $n = count($r['granted']) + count($r['revoked']);
            $this->flash('success', $n === 0 ? 'No changes.' : 'Permissions saved: ' . count($r['granted']) . ' added, ' . count($r['revoked']) . ' removed. They apply on the next click.');
            return $this->redirectTo('permissions.index');
        }, 'permissions.index');
    }

    public function restorePermissions(Request $request): Response
    {
        return $this->attempt($request, function (): Response {
            $r = (new PermissionAdminService(Database::instance()))->restoreDefaults($this->actorId());
            $n = count($r['granted']) + count($r['revoked']);
            $this->flash('success', $n === 0 ? 'Every role already matches the permission matrix.' : 'Restored the permission matrix (' . $n . ' changes).');
            return $this->redirectTo('permissions.index');
        }, 'permissions.index');
    }
}
