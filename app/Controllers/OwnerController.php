<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\OwnerDashboardService;

/**
 * GET /owner : the Owner's dashboard. Route middleware 'role:owner' admits
 * Owner accounts only (an Admin gets 403 even though Admins hold every
 * permission).
 */
final class OwnerController extends Controller
{
    public function dashboard(Request $request): Response
    {
        $user = requireLogin();
        $data = (new OwnerDashboardService(Database::instance(), null, (string) Config::get('app.timezone', 'Asia/Manila')))->build();
        return $this->view('owner/dashboard', ['title' => 'Owner dashboard', 'user' => $user, 'd' => $data]);
    }
}
