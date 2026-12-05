<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\AuthService;

/**
 * Sign-in and sign-out.
 *
 * Three sign-in pages share one implementation (AuthService), each limited
 * to its own roles (config/permissions.php 'portals'):
 *   /login        staff: Warehouse and Finance
 *   /ownerlogin   Owner accounts only
 *   /adminlogin   Admin accounts only
 * The role is checked on the server after the password; the session records
 * which page was used, and every protected route checks role or permission
 * again on each request. Lockout and network throttling are shared by all
 * three pages, so switching pages does not give an attacker more guesses.
 */
final class AuthController extends Controller
{
    /** GET /login */
    public function showLogin(Request $request): Response
    {
        return $this->showPortal($request, 'staff');
    }

    /** GET /ownerlogin */
    public function showOwnerLogin(Request $request): Response
    {
        return $this->showPortal($request, 'owner');
    }

    /** GET /adminlogin */
    public function showAdminLogin(Request $request): Response
    {
        return $this->showPortal($request, 'admin');
    }

    /** POST /login */
    public function login(Request $request): Response
    {
        return $this->attemptPortal($request, 'staff');
    }

    /** POST /ownerlogin */
    public function ownerLogin(Request $request): Response
    {
        return $this->attemptPortal($request, 'owner');
    }

    /** POST /adminlogin */
    public function adminLogin(Request $request): Response
    {
        return $this->attemptPortal($request, 'admin');
    }

    private function showPortal(Request $request, string $portal): Response
    {
        $portals = AuthService::portals();
        return $this->view('auth/login', [
            'title' => $portals[$portal]['label'],
            'portal' => $portal,
            'portals' => $portals,
            'next' => safe_next($request->query('next')),
        ], 200, 'layouts/auth');
    }

    private function attemptPortal(Request $request, string $portal): Response
    {
        $portals = AuthService::portals();
        $data = $this->validate($request, [
            'identifier' => 'required|string|max:190',
            'password' => 'required|string|max:4096',
        ], ['identifier' => 'Username or email', 'password' => 'Password']);

        $next = safe_next($request->input('next'));
        $service = Auth::service();
        $result = $service->attempt($data['identifier'], (string) $request->input('password'), $request->ip(), $request->userAgent(), $portal);

        if ($result['status'] !== AuthService::OK) {
            $message = match ($result['status']) {
                AuthService::LOCKED => 'Too many failed attempts. Try again in ' . $result['retry_minutes']
                    . ' minute' . ($result['retry_minutes'] === 1 ? '' : 's') . ', or ask your Administrator to unlock the account.',
                AuthService::INACTIVE => 'This account has been deactivated. Please contact your Administrator.',
                AuthService::THROTTLED => 'Too many sign-in attempts from this network. Please try again later.',
                AuthService::WRONG_PORTAL => 'This sign-in page is for ' . $this->roleWords($portal) . ' only.'
                    . (isset($result['user']['portal'], $portals[$result['user']['portal']])
                        ? ' Please use the ' . $portals[$result['user']['portal']]['label'] . ' page.' : ''),
                default => 'Incorrect username/email or password.',
            };
            Session::flash('message', ['type' => 'danger', 'text' => $message]);
            Session::flash('old', ['identifier' => $data['identifier']]);
            return Response::redirect(route($portals[$portal]['route'], $next !== '/' ? ['next' => $next] : []));
        }

        $service->login($result['user'], $request->ip(), $request->userAgent(), $portal);
        Auth::forget();

        if ((int) $result['user']['must_change_password'] === 1) {
            $this->flash('info', 'Welcome! Please replace your one-time password with your own before continuing.');
            return Response::redirect(route('account.password'));
        }

        // Owner and Admin land on their own dashboard unless they were sent here from a page.
        return Response::redirect($next !== '/' ? url($next) : route($portals[$portal]['home']));
    }

    private function roleWords(string $portal): string
    {
        return match ($portal) {
            'owner' => 'Owner accounts',
            'admin' => 'Admin accounts',
            default => 'Warehouse and Finance staff',
        };
    }

    /** POST /logout: back to the sign-in page this user came from. */
    public function logout(Request $request): Response
    {
        $portal = AuthService::currentPortal() ?? 'staff';
        Auth::service()->logout();
        Auth::forget();
        Session::start($request->basePath()); // fresh, empty session for the flash message
        $this->flash('success', 'You have been signed out.');
        return Response::redirect(route(AuthService::portals()[$portal]['route'] ?? 'login'));
    }
}
