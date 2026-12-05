<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\AdminDashboardService;

/**
 * GET /admin : the Administrator's dashboard. Route middleware 'role:admin'
 * admits Admin accounts only (an Owner gets 403).
 */
final class AdminController extends Controller
{
    public function dashboard(Request $request): Response
    {
        $user = requireLogin();
        $data = (new AdminDashboardService(Database::instance()))->build();
        return $this->view('admin/dashboard', ['title' => 'Admin dashboard', 'user' => $user, 'd' => $data]);
    }
}
