<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\PurchaseService;
use App\Services\SupplierService;

/**
 * Stock-in / purchases.
 *   view:     purchases.view   (all four roles)
 *   record and reverse: purchases.manage (Warehouse, Owner, Admin)
 */
final class PurchaseController extends Controller
{
    private function purchases(): PurchaseService
    {
        return new PurchaseService(Database::instance(), timezone: (string) Config::get('app.timezone', 'Asia/Manila'));
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'supplier', 'status', 'from', 'to']);
        return $this->view('purchases/index', [
            'title' => 'Stock-in / Purchases',
            'pager' => $this->purchases()->search($filters, $this->page($request)),
            'query' => $filters,
            'suppliers' => (new SupplierService(Database::instance()))->options(),
        ]);
    }

    public function create(Request $request): Response
    {
        $key = old('idempotency_key', '');
        return $this->view('purchases/create', [
            'title' => 'Record stock-in',
            'formKey' => is_string($key) && preg_match('/^[0-9a-f]{64}$/', $key) ? $key : PurchaseService::newFormKey(),
            'suppliers' => (new SupplierService(Database::instance()))->options(),
            'products' => $this->purchases()->productOptions(),
            'today' => $this->purchases()->today(),
            'selectedSupplier' => ctype_digit((string) $request->query('supplier')) ? (string) $request->query('supplier') : '',
        ]);
    }

    public function store(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $r = $this->purchases()->create($request->all(), $this->actorId());
            $this->flash($r['duplicate'] ? 'info' : 'success', $r['duplicate']
                ? 'This purchase was already saved (the form was sent twice). Stock was added only once.'
                : 'Stock-in saved. Stock levels have been updated.');
            return $this->redirectTo('purchases.show', ['id' => $r['id']]);
        }, 'purchases.create');
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $service = $this->purchases();
        $purchase = $service->find($id) ?? $this->abort(404, 'Purchase not found.');
        return $this->view('purchases/show', [
            'title' => $purchase['po_number'],
            'purchase' => $purchase,
            'items' => $service->items($id),
        ]);
    }

    public function reverse(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->purchases()->reverse($id, (string) $request->input('reversal_reason', ''), $this->actorId());
            $this->flash('success', 'Purchase reversed. The received stock was taken back out.');
            return $this->redirectTo('purchases.show', ['id' => $id]);
        }, 'purchases.show', ['id' => $id]);
    }

    public function storePayment(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->purchases()->recordPayment($id, $request->all(), $this->actorId());
            $this->flash('success', 'Payment recorded and deducted from the account.');
            return $this->redirectTo('purchases.show', ['id' => $id]);
        }, 'purchases.show', ['id' => $id]);
    }

    public function reversePayment(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->purchases()->reversePayment($id, (int) $request->param('payment'), (string) $request->input('reversal_reason', ''), $this->actorId());
            $this->flash('success', 'Payment reversed. The amount was returned to the account.');
            return $this->redirectTo('purchases.show', ['id' => $id]);
        }, 'purchases.show', ['id' => $id]);
    }
}
