<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\PasswordResetService;

final class PasswordResetController extends Controller
{
    private function service(): PasswordResetService
    {
        return new PasswordResetService(Database::instance());
    }

    /** GET /forgot-password */
    public function showForgot(Request $request): Response
    {
        return $this->view('auth/forgot', ['title' => 'Forgot password'], 200, 'layouts/auth');
    }

    /** POST /forgot-password */
    public function sendForgot(Request $request): Response
    {
        $data = $this->validate($request, ['identifier' => 'required|string|max:190'], ['identifier' => 'Username or email']);
        $this->service()->recordRequest($data['identifier'], $request->ip());

        // Same answer whether or not the account exists (no account discovery).
        $this->flash('info', 'Your request has been recorded. If the account exists, your Administrator will give you a '
            . 'password-reset link. Reset links are not sent by email yet.');
        return Response::redirect(route('login'));
    }

    /** GET /reset-password/{token} */
    public function showReset(Request $request): Response
    {
        $token = (string) $request->param('token');
        $valid = $this->service()->findValid($token);
        if ($valid === null) {
            return $this->view('auth/reset_invalid', ['title' => 'Reset link not valid'], 410, 'layouts/auth');
        }
        return $this->view('auth/reset', [
            'title' => 'Set a new password',
            'token' => $token,
            'name' => $valid['full_name'],
            'username' => $valid['username'],
        ], 200, 'layouts/auth');
    }

    /** POST /reset-password/{token} */
    public function reset(Request $request): Response
    {
        $token = (string) $request->param('token');
        $errors = $this->service()->reset(
            $token,
            (string) $request->input('password', ''),
            (string) $request->input('password_confirmation', '')
        );

        if ($errors !== []) {
            Session::flash('errors', ['password' => $errors]);
            return Response::redirect(route('password.reset', ['token' => $token]));
        }

        // Any session in this browser is signed out as well.
        if (Auth::check()) {
            Auth::service()->logout();
            Auth::forget();
            Session::start($request->basePath());
        }
        $this->flash('success', 'Your password has been changed. Sign in with your new password.');
        return Response::redirect(route('login'));
    }
}
