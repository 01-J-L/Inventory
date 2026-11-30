<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\DashboardService;

/**
 * GET / : the role-specific dashboard. Every signed-in user may open it;
 * DashboardService includes only the widgets their role is allowed to see.
 */
final class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $user = requireLogin();
        $data = (new DashboardService(Database::instance(), Auth::permissions(), null, (string) Config::get('app.timezone', 'Asia/Manila')))->build();

        return $this->view('dashboard/index', [
            'title' => 'Dashboard',
            'user' => $user,
            'd' => $data,
        ]);
    }
}
