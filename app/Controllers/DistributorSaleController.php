<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\DistributorSaleService;
use App\Services\SaleService;
use App\Services\SettingsService;
use App\Support\BusinessContext;

/**
 * Distributor downstream sales and distributor inventory (0011).
 *   view: distributor_sales.view
 *   record sales, collections, stock adjustments: distributor_sales.manage
 *   void a sale, reverse a collection: distributor_sales.manage AND sales.void
 *   (the same Owner/Admin rule as voiding a Naturganic sale)
 */
final class DistributorSaleController extends Controller
{
    private function service(): DistributorSaleService
    {
        return new DistributorSaleService(Database::instance(), timezone: (string) Config::get('app.timezone', 'Asia/Manila'));
    }

    /** @return list<array<string, mixed>> */
    private function productOptions(): array
    {
        return Database::instance()->fetchAll("SELECT id, CONCAT(name, ' (', sku, ')') AS name FROM products WHERE business_id = ? ORDER BY name", [BusinessContext::id()]);
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'distributor', 'product', 'payment', 'status', 'from', 'to']);
        $svc = $this->service();
        return $this->view('distributor_sales/index', [
            'title' => 'Distributor sales',
            'pager' => $svc->search($filters, $this->page($request)),
            'query' => $filters,
            'distributors' => $svc->distributorOptions(false),
            'products' => $this->productOptions(),
        ]);
    }

    public function create(Request $request): Response
    {
        $svc = $this->service();
        return $this->view('distributor_sales/form', [
            'title' => 'Record a distributor sale',
            'distributors' => $svc->distributorOptions(),
            'stock' => $svc->sellable(),
            'formKey' => SaleService::newFormKey(),
            'methods' => DistributorSaleService::METHODS,
            'selected' => (string) ($request->query('distributor') ?? ''),
            'pageScripts' => ['distributor_sale.js'],
        ]);
    }

    public function store(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $r = $this->service()->record($request->all(), $this->actorId());
            $this->flash($r['duplicate'] ? 'info' : 'success', $r['duplicate'] ? 'This sale was already saved.' : 'Distributor sale recorded. Only the distributor\'s stock changed.');
            return $this->redirectTo('distributor_sales.show', ['id' => $r['id']]);
        }, 'distributor_sales.create');
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $svc = $this->service();
        $sale = $svc->find($id) ?? $this->abort(404, 'Distributor sale not found.');
        return $this->view('distributor_sales/show', [
            'title' => $sale['sale_number'],
            'sale' => $sale,
            'items' => $svc->items($id),
            'payments' => $svc->payments($id),
            'methods' => DistributorSaleService::METHODS,
        ]);
    }

    public function receipt(Request $request): Response
    {
        $id = (int) $request->param('id');
        $svc = $this->service();
        $sale = $svc->find($id) ?? $this->abort(404, 'Distributor sale not found.');
        return Response::html(View::render('distributor_sales/receipt', [
            'title' => 'Sales record ' . $sale['sale_number'],
            'sale' => $sale,
            'items' => $svc->items($id),
            'payments' => $svc->payments($id),
            'company' => (string) SettingsService::get('company.name', 'Naturganic Corpo'),
            'width' => SettingsService::int('receipt.paper_width_mm', 80) === 58 ? 58 : 80,
        ], null));
    }

    public function storePayment(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->service()->recordPayment($id, $request->all(), $this->actorId());
            $this->flash('success', 'Collection recorded on the distributor\'s sale.');
            return $this->redirectTo('distributor_sales.show', ['id' => $id]);
        }, 'distributor_sales.show', ['id' => $id]);
    }

    public function reversePayment(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->service()->reversePayment($id, (int) $request->param('payment'), (string) $request->input('reversal_reason', ''), $this->actorId());
            $this->flash('success', 'Collection reversed.');
            return $this->redirectTo('distributor_sales.show', ['id' => $id]);
        }, 'distributor_sales.show', ['id' => $id]);
    }

    public function void(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->service()->void($id, (string) $request->input('void_reason', ''), $this->actorId());
            $this->flash('success', 'Distributor sale voided. The units went back into the distributor\'s stock.');
            return $this->redirectTo('distributor_sales.show', ['id' => $id]);
        }, 'distributor_sales.show', ['id' => $id]);
    }

    // ------------------------------------------------------------ distributor inventory

    public function stock(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'distributor', 'product', 'stock', 'type', 'from', 'to']);
        $svc = $this->service();
        $rows = $svc->stock($filters);
        return $this->view('distributor_sales/stock', [
            'title' => 'Distributor inventory',
            'rows' => $rows,
            'moves' => $svc->movements($filters, $this->page($request)),
            'query' => $filters,
            'distributors' => $svc->distributorOptions(false),
            'products' => $this->productOptions(),
        ]);
    }

    public function adjust(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $this->service()->adjust($request->all(), $this->actorId());
            $this->flash('success', 'Distributor stock adjusted.');
            return $this->redirectTo('distributor_stock.index');
        }, 'distributor_stock.index');
    }
}
