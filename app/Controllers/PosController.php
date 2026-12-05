<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\SaleService;

/** The point-of-sale screen. Needs sales.create (Finance, Owner, Admin). */
final class PosController extends Controller
{
    private function sales(): SaleService
    {
        return new SaleService(Database::instance(), timezone: (string) Config::get('app.timezone', 'Asia/Manila'));
    }

    public function index(Request $request): Response
    {
        $key = old('idempotency_key', '');
        $service = $this->sales();
        return $this->view('pos/index', [
            'title' => 'Point of Sale',
            'formKey' => is_string($key) && preg_match('/^[0-9a-f]{64}$/', $key) ? $key : SaleService::newFormKey(),
            'products' => $service->posProducts(),
            'distributors' => $service->distributorOptions(),
            'accounts' => $service->accountOptions(),
            'methods' => SaleService::allowedMethods(),
            'businessCode' => \App\Core\Business::code(\App\Core\Auth::service()->database()),
            'pageScripts' => ['pos.js'],
        ]);
    }

    public function checkout(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $r = $this->sales()->checkout($request->all(), $this->actorId());
            $this->flash($r['duplicate'] ? 'info' : 'success', $r['duplicate']
                ? 'This sale was already saved (the form was sent twice). Stock and payment were recorded only once.'
                : 'Sale completed.');
            return Response::redirect(route('sales.show', ['id' => $r['id']]) . '?done=1');
        }, 'pos.index');
    }
}
