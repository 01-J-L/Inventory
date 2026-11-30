<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\SupplierService;

final class SupplierController extends Controller
{
    private function suppliers(): SupplierService
    {
        return new SupplierService(Database::instance());
    }

    public function index(Request $request): Response
    {
        $filters = $this->filters($request, ['q', 'status']);
        return $this->view('suppliers/index', [
            'title' => 'Suppliers',
            'pager' => $this->suppliers()->search($filters, $this->page($request)),
            'query' => $filters,
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->view('suppliers/form', ['title' => 'Add a supplier', 'supplier' => []]);
    }

    public function store(Request $request): Response
    {
        return $this->attempt($request, function () use ($request): Response {
            $id = $this->suppliers()->create($request->all(), $this->actorId());
            $this->flash('success', 'Supplier added.');
            return $this->redirectTo('suppliers.show', ['id' => $id]);
        }, 'suppliers.create');
    }

    public function show(Request $request): Response
    {
        $id = (int) $request->param('id');
        $supplier = $this->suppliers()->find($id) ?? $this->abort(404, 'Supplier not found.');
        return $this->view('suppliers/show', [
            'title' => $supplier['name'],
            'supplier' => $supplier,
            'products' => $this->suppliers()->products($id),
            'purchaseSummary' => hasPermission('purchases.view') ? (new \App\Services\PurchaseService(Database::instance()))->supplierSummary($id) : null,
        ]);
    }

    public function edit(Request $request): Response
    {
        $supplier = $this->suppliers()->find((int) $request->param('id')) ?? $this->abort(404, 'Supplier not found.');
        return $this->view('suppliers/form', ['title' => 'Edit ' . $supplier['name'], 'supplier' => $supplier]);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $this->suppliers()->update($id, $request->all(), $this->actorId());
            $this->flash('success', 'Supplier saved.');
            return $this->redirectTo('suppliers.show', ['id' => $id]);
        }, 'suppliers.edit', ['id' => $id]);
    }

    public function status(Request $request): Response
    {
        $id = (int) $request->param('id');
        return $this->attempt($request, function () use ($request, $id): Response {
            $status = (string) $request->input('status');
            $this->suppliers()->setStatus($id, $status, $this->actorId());
            $this->flash('success', $status === 'active' ? 'Supplier activated.' : 'Supplier deactivated.');
            return $this->redirectTo('suppliers.show', ['id' => $id]);
        }, 'suppliers.show', ['id' => $id]);
    }
}
