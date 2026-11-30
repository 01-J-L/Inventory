<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\SaleService;
use App\Services\SettingsService;

/**
 * Sales history, sale details, receipts, later payments and voids.
 *   view: sales.view · record payments: sales.create · void, reverse payments: sales.void
 * Cost and profit are shown only with distributor_profit.view or reports.view.
 */
final class SaleController extends Controller
{
    private function sales(): SaleService
    {
        return new SaleService(Database::instance(), timezone: (string) Config::get('app.timezone', 'Asia/Manila'));
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'customer', 'distributor', 'status', 'payment', 'from', 'to']);
        $service = $this->sales();
        return $this->view('sales/index', [
            'title' => 'Sales history',
            'pager' => $service->search($filters, $this->page($request)),
            'query' => $filters,
            'distributors' => $service->distributorOptions(),
        ]);
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $service = $this->sales();
        $order = $service->find($id) ?? $this->abort(404, 'Sale not found.');
        return $this->view('sales/show', [
            'title' => $order['order_number'],
            'order' => $order,
            'items' => $service->items($id),
            'payments' => $service->payments($id),
            'accounts' => hasPermission('sales.create') ? $service->accountOptions() : [],
            'methods' => SaleService::allowedMethods(),
            'justDone' => $request->query('done') === '1',
        ]);
    }

    public function receipt(Request $request): Response
    {
        $id = (int) $request->param('id');
        $service = $this->sales();
        $order = $service->find($id) ?? $this->abort(404, 'Sale not found.');
        return Response::html(View::render('sales/receipt', [
            'title' => 'Receipt ' . $order['order_number'],
            'order' => $order,
            'items' => $service->items($id),
            'payments' => $service->payments($id),
            'company' => [
                'name' => (string) SettingsService::get('company.name', 'Naturganic Corpo'),
                'address' => (string) SettingsService::get('company.address', ''),
                'phone' => (string) SettingsService::get('company.phone', ''),
                'tin' => (string) SettingsService::get('company.tin', ''),
            ],
            'receipt' => [
                'type' => (string) SettingsService::get('receipt.type', 'acknowledgement'),
                'header' => (string) SettingsService::get('receipt.header', ''),
                'footer' => (string) SettingsService::get('receipt.footer', ''),
                'width' => SettingsService::int('receipt.paper_width_mm', 80) === 58 ? 58 : 80,
            ],
            'autoPrint' => $request->query('print') === '1',
        ], null));
    }

    public function storePayment(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->sales()->recordPayment($id, $request->all(), $this->actorId());
            $this->flash('success', 'Payment recorded.');
            return $this->redirectTo('sales.show', ['id' => $id]);
        }, 'sales.show', ['id' => $id]);
    }

    public function reversePayment(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->sales()->reversePayment($id, (int) $request->param('payment'), (string) $request->input('reversal_reason', ''), $this->actorId());
            $this->flash('success', 'Payment reversed. The amount was taken back out of the account.');
            return $this->redirectTo('sales.show', ['id' => $id]);
        }, 'sales.show', ['id' => $id]);
    }

    public function void(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->sales()->void($id, (string) $request->input('void_reason', ''), $this->actorId());
            $this->flash('success', 'Sale voided. The stock was returned and its payments reversed.');
            return $this->redirectTo('sales.show', ['id' => $id]);
        }, 'sales.show', ['id' => $id]);
    }
}
