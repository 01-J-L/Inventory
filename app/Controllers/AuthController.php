<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\AuthService;

final class AuthController extends Controller
{
    /** GET /login */
    public function showLogin(Request $request): Response
    {
        return $this->view('auth/login', [
            'title' => 'Sign in',
            'next' => safe_next($request->query('next')),
        ], 200, 'layouts/auth');
    }

    /** POST /login */
    public function login(Request $request): Response
    {
        $data = $this->validate($request, [
            'identifier' => 'required|string|max:190',
            'password' => 'required|string|max:4096',
        ], ['identifier' => 'Username or email', 'password' => 'Password']);

        $next = safe_next($request->input('next'));
        $service = Auth::service();
        $result = $service->attempt($data['identifier'], (string) $request->input('password'), $request->ip(), $request->userAgent());

        if ($result['status'] !== AuthService::OK) {
            $message = match ($result['status']) {
                AuthService::LOCKED => 'Too many failed attempts. Try again in ' . $result['retry_minutes']
                    . ' minute' . ($result['retry_minutes'] === 1 ? '' : 's') . ', or ask your Administrator to unlock the account.',
                AuthService::INACTIVE => 'This account has been deactivated. Please contact your Administrator.',
                AuthService::THROTTLED => 'Too many sign-in attempts from this network. Please try again later.',
                default => 'Incorrect username/email or password.',
            };
            Session::flash('message', ['type' => 'danger', 'text' => $message]);
            Session::flash('old', ['identifier' => $data['identifier']]);
            return Response::redirect(route('login', $next !== '/' ? ['next' => $next] : []));
        }

        $service->login($result['user'], $request->ip(), $request->userAgent());
        Auth::forget();

        if ((int) $result['user']['must_change_password'] === 1) {
            $this->flash('info', 'Welcome! Please replace your one-time password with your own before continuing.');
            return Response::redirect(route('account.password'));
        }

        return Response::redirect(url($next));
    }

    /** POST /logout */
    public function logout(Request $request): Response
    {
        Auth::service()->logout();
        Auth::forget();
        Session::start($request->basePath()); // fresh, empty session for the flash message
        $this->flash('success', 'You have been signed out.');
        return Response::redirect(route('login'));
    }
}
